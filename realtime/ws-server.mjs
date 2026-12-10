import http from 'node:http';
import net from 'node:net';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import {
  WordChainDictionary,
  normalizeVietnamesePhrase,
  splitSyllables,
} from './vietnamese-data.mjs';

// ============================================================================
// 1. Read Laravel .env Configuration (APP_KEY, DB_DATABASE, REDIS, WS_PORT)
// ============================================================================
function loadLaravelEnv(envPath) {
  const cfg = {};
  if (!fs.existsSync(envPath)) return cfg;
  const lines = fs.readFileSync(envPath, 'utf8').split(/\r?\n/);
  for (const line of lines) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#')) continue;
    const idx = trimmed.indexOf('=');
    if (idx === -1) continue;
    const k = trimmed.slice(0, idx).trim();
    let v = trimmed.slice(idx + 1).trim();
    if ((v.startsWith('"') && v.endsWith('"')) || (v.startsWith("'") && v.endsWith("'"))) {
      v = v.slice(1, -1);
    }
    cfg[k] = v;
  }
  return cfg;
}

const ROOT_DIR = process.cwd();
const envCfg = loadLaravelEnv(path.join(ROOT_DIR, '.env'));
const APP_KEY = process.env.APP_KEY || envCfg.APP_KEY || 'partyverse-laravel-fallback-key';
const WS_PORT = Number(process.env.WS_PORT || envCfg.WS_PORT || 6001);
const DB_PATH =
  process.env.SQLITE_DB_PATH ||
  envCfg.DB_DATABASE ||
  path.join(ROOT_DIR, 'database', 'database.sqlite');

// ============================================================================
// 2. Shared Laravel Relational Database Access (node:sqlite WAL mode)
// ============================================================================
const sqlite = new DatabaseSync(DB_PATH);
sqlite.exec('PRAGMA journal_mode = WAL;');
sqlite.exec('PRAGMA busy_timeout = 5000;');

const dictionary = new WordChainDictionary();

function reloadApprovedCommunityWords() {
  try {
    const rows = sqlite
      .prepare("SELECT content_data FROM game_contents WHERE game_type = 'word_chain' AND is_approved = 1")
      .all();
    for (const r of rows) {
      const parsed = JSON.parse(r.content_data);
      if (parsed?.word) dictionary.addWord(parsed.word);
    }
  } catch {
    // Table might still be migrating on boot
  }
}
reloadApprovedCommunityWords();

function computeLevelFromXp(xp) {
  return Math.max(1, Math.floor(Math.sqrt(Math.max(0, xp) / 100)) + 1);
}

function getLaravelUser(userId) {
  const row = sqlite.prepare('SELECT * FROM users WHERE id = ?').get(Number(userId));
  if (!row) return null;
  let isBanned = Boolean(row.is_banned);
  if (isBanned && row.banned_until && new Date(row.banned_until).getTime() < Date.now()) {
    sqlite
      .prepare('UPDATE users SET is_banned = 0, ban_reason = NULL, banned_until = NULL WHERE id = ?')
      .run(Number(userId));
    isBanned = false;
  }
  return {
    id: Number(row.id),
    username: String(row.username),
    nickname: String(row.nickname || row.username),
    avatarUrl: String(row.avatar_url || 'avatar-fox'),
    role: String(row.role || 'user'),
    level: Number(row.level || 1),
    xp: Number(row.xp || 0),
    totalScore: Number(row.total_score || 0),
    winsCount: Number(row.wins_count || 0),
    isBanned,
    banReason: row.ban_reason ? String(row.ban_reason) : null,
  };
}

function getLaravelRoomRow(roomCode) {
  return sqlite
    .prepare('SELECT * FROM rooms WHERE UPPER(room_code) = ?')
    .get(String(roomCode).trim().toUpperCase());
}

function loadApprovedGameContents(gameType, category) {
  let sql = 'SELECT category, content_data FROM game_contents WHERE game_type = ? AND is_approved = 1';
  const args = [gameType];
  if (category && category !== 'Tất cả') {
    sql += ' AND category = ?';
    args.push(category);
  }
  const rows = sqlite.prepare(sql).all(...args);
  return rows.map((r) => ({
    category: String(r.category),
    ...JSON.parse(String(r.content_data)),
  }));
}

export function signLaravelRealtimeTicket(userId, secret = APP_KEY) {
  const payload = Buffer.from(
    JSON.stringify({ uid: Number(userId), exp: Math.floor(Date.now() / 1000) + 86400 })
  ).toString('base64url');
  const sig = crypto.createHmac('sha256', secret).update(payload).digest('hex');
  return `${payload}.${sig}`;
}

export function verifyLaravelRealtimeTicket(ticket, secret = APP_KEY) {
  if (!ticket || typeof ticket !== 'string' || !ticket.includes('.')) return null;
  const [b64, sig] = ticket.split('.');
  const expected = crypto.createHmac('sha256', secret).update(b64).digest('hex');
  if (sig.length !== expected.length) return null;
  if (!crypto.timingSafeEqual(Buffer.from(sig), Buffer.from(expected))) return null;
  try {
    const data = JSON.parse(Buffer.from(b64, 'base64url').toString('utf8'));
    if (!data.uid || (data.exp && data.exp < Math.floor(Date.now() / 1000))) return null;
    return Number(data.uid);
  } catch {
    return null;
  }
}

// ============================================================================
// 3. Redis RESP Pub/Sub & In-Memory Cache Synchronization (Section 1 & 6.2)
// ============================================================================
class RedisOrMemorySync {
  constructor() {
    this.mode = 'memory-fallback';
    this.memoryCache = new Map();
    this.redisPub = null;
  }

  async tryConnectRedis() {
    const host = process.env.REDIS_HOST || envCfg.REDIS_HOST;
    const port = Number(process.env.REDIS_PORT || envCfg.REDIS_PORT || 6379);
    if (!host || host === 'null' || host === 'none') return;

    await new Promise((resolve) => {
      const sock = net.createConnection({ host, port, timeout: 800 }, () => {
        sock.write('*1\r\n$4\r\nPING\r\n');
      });
      sock.once('data', (buf) => {
        if (buf.toString().includes('+PONG')) {
          this.redisPub = sock;
          this.mode = `redis (${host}:${port})`;
        } else {
          sock.destroy();
        }
        resolve();
      });
      sock.once('error', () => {
        sock.destroy();
        resolve();
      });
      sock.once('timeout', () => {
        sock.destroy();
        resolve();
      });
    });
  }

  setRoomState(roomCode, state) {
    const json = JSON.stringify(state);
    this.memoryCache.set(`room:${roomCode}`, json);
    if (this.redisPub && !this.redisPub.destroyed) {
      const key = `partyverse:room:${roomCode}`;
      const cmd = `*5\r\n$3\r\nSET\r\n$${Buffer.byteLength(key)}\r\n${key}\r\n$${Buffer.byteLength(
        json
      )}\r\n${json}\r\n$2\r\nEX\r\n$4\r\n3600\r\n`;
      this.redisPub.write(cmd);
    }
  }
}

const cacheSync = new RedisOrMemorySync();

// ============================================================================
// 4. Sliding-Window Rate Limiter (Section 6.3 Server-Authoritative Anti-Cheat)
// ============================================================================
class RateLimiter {
  constructor(maxHits, windowMs) {
    this.maxHits = maxHits;
    this.windowMs = windowMs;
    this.buckets = new Map();
  }

  allow(key) {
    const now = Date.now();
    const cutoff = now - this.windowMs;
    const arr = (this.buckets.get(key) || []).filter((t) => t > cutoff);
    if (arr.length >= this.maxHits) {
      this.buckets.set(key, arr);
      return false;
    }
    arr.push(now);
    this.buckets.set(key, arr);
    return true;
  }
}

const inputLimiter = new RateLimiter(18, 2000);
const chatLimiter = new RateLimiter(8, 3000);
const canvasLimiter = new RateLimiter(35, 1000); // 50ms batching = 20 batches/sec

// ============================================================================
// 5. RFC 6455 Native WebSocket Frame Codec (Zero external dependencies!)
// ============================================================================
const WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

function encodeWsFrame(text, opcode = 0x01) {
  const payload = Buffer.isBuffer(text) ? text : Buffer.from(text, 'utf8');
  const len = payload.length;
  let header;
  if (len < 126) {
    header = Buffer.alloc(2);
    header[0] = 0x80 | opcode;
    header[1] = len;
  } else if (len < 65536) {
    header = Buffer.alloc(4);
    header[0] = 0x80 | opcode;
    header[1] = 126;
    header.writeUInt16BE(len, 2);
  } else {
    header = Buffer.alloc(10);
    header[0] = 0x80 | opcode;
    header[1] = 127;
    header.writeBigUInt64BE(BigInt(len), 2);
  }
  return Buffer.concat([header, payload]);
}

class WsClientConnection {
  constructor(socket, user) {
    this.id = crypto.randomUUID();
    this.socket = socket;
    this.user = user;
    this.buffer = Buffer.alloc(0);
    this.closed = false;
    this.roomCode = null;
    this.inLobby = false;

    socket.setNoDelay(true);
    socket.on('data', (chunk) => this.onData(chunk));
    socket.on('close', () => this.handleClose());
    socket.on('error', () => this.handleClose());
  }

  onData(chunk) {
    this.buffer = Buffer.concat([this.buffer, chunk]);
    while (this.buffer.length >= 2) {
      const firstByte = this.buffer[0];
      const secondByte = this.buffer[1];
      const opcode = firstByte & 0x0f;
      const isMasked = (secondByte & 0x80) !== 0;
      let payloadLen = secondByte & 0x7f;
      let offset = 2;

      if (payloadLen === 126) {
        if (this.buffer.length < 4) return;
        payloadLen = this.buffer.readUInt16BE(2);
        offset = 4;
      } else if (payloadLen === 127) {
        if (this.buffer.length < 10) return;
        payloadLen = Number(this.buffer.readBigUInt64BE(2));
        offset = 10;
      }

      if (payloadLen > 262144) {
        this.close();
        return;
      }

      const maskLen = isMasked ? 4 : 0;
      if (this.buffer.length < offset + maskLen + payloadLen) return;

      let payload = this.buffer.subarray(offset + maskLen, offset + maskLen + payloadLen);
      if (isMasked) {
        const mask = this.buffer.subarray(offset, offset + 4);
        const unmasked = Buffer.allocUnsafe(payloadLen);
        for (let i = 0; i < payloadLen; i++) {
          unmasked[i] = payload[i] ^ mask[i & 3];
        }
        payload = unmasked;
      }

      this.buffer = this.buffer.subarray(offset + maskLen + payloadLen);

      if (opcode === 0x08) {
        this.close();
        return;
      } else if (opcode === 0x09) {
        // Ping -> Pong
        this.sendRawFrame(encodeWsFrame(payload, 0x0a));
      } else if (opcode === 0x01) {
        try {
          const msg = JSON.parse(payload.toString('utf8'));
          this.onMessage?.(msg);
        } catch {
          // ignore invalid JSON
        }
      }
    }
  }

  sendEvent(event, data) {
    if (this.closed || this.socket.destroyed) return;
    const frame = encodeWsFrame(JSON.stringify({ event, data }));
    this.sendRawFrame(frame);
  }

  sendRawFrame(frameBuffer) {
    if (this.closed || this.socket.destroyed) return;
    try {
      this.socket.write(frameBuffer);
    } catch {
      this.handleClose();
    }
  }

  close() {
    if (this.closed) return;
    try {
      this.socket.end(encodeWsFrame(Buffer.alloc(0), 0x08));
    } catch {
      this.socket.destroy();
    }
    this.handleClose();
  }

  handleClose() {
    if (this.closed) return;
    this.closed = true;
    this.onClose?.();
  }
}

// ============================================================================
// 6. Modular Mini-Game Plugin Architecture (Section 4)
//    Each plugin implements: onStart(ctx), onPlayerInput(ctx, uid, data),
//    onTimerTick(ctx, remainingMs), onEnd(ctx), getPublicView(ctx)
// ============================================================================

class WordChainArenaPlugin {
  constructor() {
    this.gameType = 'word_chain';
    this.roundNumber = 0;
    this.totalRounds = 5;
    this.currentWord = 'bàn học';
    this.requiredPrefix = 'học';
    this.usedWords = new Set();
    this.recentWords = [];
    this.submissions = new Map();
    this.roundStartedAt = 0;
    this.roundDurationMs = 12000;
    this.roundSummary = null;
    this.initialPlayers = 1;
  }

  onStart(ctx) {
    reloadApprovedCommunityWords();
    this.roundNumber = 0;
    this.totalRounds = Math.max(2, Number(ctx.settings.totalRounds) || 5);
    this.usedWords.clear();
    this.recentWords = [];
    this.submissions.clear();
    this.roundSummary = null;
    this.initialPlayers = ctx.getConnectedParticipants().length;
    for (const p of ctx.getParticipants()) ctx.setEliminated(p.userId, false);

    this.setRootWord(dictionary.pickGoodRootWord(this.usedWords));
    ctx.sendSystemChat(
      `Đấu trường Nối từ khởi động! Từ gốc: "${this.currentWord.toUpperCase()}". Hãy nhập từ ghép 2 tiếng bắt đầu bằng "${this.requiredPrefix}"!`
    );
    this.nextRound(ctx);
  }

  setRootWord(word) {
    const norm = normalizeVietnamesePhrase(word);
    const parts = splitSyllables(norm);
    this.currentWord = norm;
    this.requiredPrefix = parts[parts.length - 1] || '';
    this.usedWords.add(norm);
    this.recentWords = [norm, ...this.recentWords].slice(0, 8);
  }

  nextRound(ctx) {
    this.roundNumber += 1;
    this.submissions.clear();
    this.roundSummary = null;
    const sec = Math.min(30, Math.max(8, Number(ctx.settings.turnDurationSec) || 12));
    this.roundDurationMs = sec * 1000;
    this.roundStartedAt = Date.now();
    ctx.startRoundTimer(sec, () => this.evaluateRound(ctx));
    ctx.broadcastGameState();
  }

  onPlayerInput(ctx, userId, payload) {
    const p = ctx.getParticipant(userId);
    if (!p) return;
    if (p.isEliminated) {
      ctx.emitToUser(userId, 'game:input_result', {
        ok: false,
        reason: 'Bạn đã bị loại ở vòng trước, hãy cổ vũ các đấu sĩ còn lại!',
      });
      return;
    }
    if (this.submissions.has(userId)) {
      ctx.emitToUser(userId, 'game:input_result', {
        ok: false,
        reason: 'Bạn đã chốt từ hợp lệ cho vòng này rồi!',
      });
      return;
    }

    const norm = normalizeVietnamesePhrase(payload?.word || '');
    const parts = splitSyllables(norm);
    if (parts.length !== 2) {
      ctx.emitToUser(userId, 'game:input_result', {
        ok: false,
        reason: 'Từ nối phải là từ ghép tiếng Việt gồm đúng 2 tiếng!',
      });
      return;
    }
    if (parts[0] !== this.requiredPrefix) {
      ctx.emitToUser(userId, 'game:input_result', {
        ok: false,
        reason: `Từ của bạn phải bắt đầu bằng tiếng "${this.requiredPrefix}"!`,
      });
      return;
    }
    if (this.usedWords.has(norm)) {
      ctx.emitToUser(userId, 'game:input_result', {
        ok: false,
        reason: `Từ "${norm}" đã được sử dụng trong trận này!`,
      });
      return;
    }
    if (!dictionary.isValidCompound(norm)) {
      ctx.emitToUser(userId, 'game:input_result', {
        ok: false,
        reason: `"${norm}" không có trong từ điển từ ghép chuẩn! Hãy thử từ khác!`,
      });
      return;
    }

    const elapsed = Math.max(0, Date.now() - this.roundStartedAt);
    const speedRatio = Math.max(0.2, 1 - elapsed / this.roundDurationMs);
    const pts = Math.round(100 + 120 * speedRatio) + Math.min(80, p.streakCount * 15);

    ctx.addScore(userId, pts, { incrementStreak: true });
    this.submissions.set(userId, {
      userId,
      nickname: p.nickname,
      word: norm,
      submittedAt: Date.now(),
      pointsAdded: pts,
    });

    ctx.emitToUser(userId, 'game:input_result', {
      ok: true,
      message: `Chính xác: "${norm}" (+${pts} điểm)!`,
    });
    ctx.broadcastGameState();

    const alive = ctx.getConnectedParticipants().filter((x) => !x.isEliminated);
    if (alive.length > 0 && alive.every((x) => this.submissions.has(x.userId))) {
      this.evaluateRound(ctx);
    }
  }

  onTimerTick() {}

  evaluateRound(ctx) {
    const aliveBefore = ctx.getConnectedParticipants().filter((x) => !x.isEliminated);
    const eliminated = [];
    for (const p of aliveBefore) {
      if (!this.submissions.has(p.userId)) {
        ctx.setEliminated(p.userId, true);
        ctx.addScore(p.userId, 0, { resetStreak: true });
        eliminated.push(p.nickname);
      }
    }

    const ordered = Array.from(this.submissions.values()).sort((a, b) => a.submittedAt - b.submittedAt);
    for (const s of ordered) this.usedWords.add(s.word);

    let nextWord = null;
    for (const s of ordered) {
      const lastSyl = splitSyllables(s.word)[1];
      if (dictionary.getContinuations(lastSyl, this.usedWords).length >= 2) {
        nextWord = s.word;
        break;
      }
    }
    if (!nextWord) nextWord = dictionary.pickGoodRootWord(this.usedWords);

    const aliveAfter = ctx.getConnectedParticipants().filter((x) => !x.isEliminated);
    this.roundSummary = {
      title: `Kết thúc Vòng ${this.roundNumber}/${this.totalRounds}`,
      correctAnswer: `Từ gốc kế tiếp: "${nextWord.toUpperCase()}"`,
      explanation: `${ordered.length} đấu sĩ vượt qua • ${eliminated.length} người bị loại.`,
      fastestPlayers: ordered.slice(0, 3).map((s) => ({
        nickname: `${s.nickname} ("${s.word}")`,
        pointsAdded: s.pointsAdded,
      })),
    };

    const done =
      this.roundNumber >= this.totalRounds ||
      (this.initialPlayers > 1 && aliveAfter.length <= 1) ||
      (this.initialPlayers <= 1 && aliveAfter.length === 0);

    ctx.enterRoundSummary(3800, () => {
      if (done) ctx.finishMatch();
      else {
        this.setRootWord(nextWord);
        this.nextRound(ctx);
      }
    });
  }

  onEnd() {
    this.submissions.clear();
  }

  getPublicView(ctx) {
    return {
      gameType: this.gameType,
      roundNumber: this.roundNumber,
      totalRounds: this.totalRounds,
      roundEndsAt: ctx.roundEndsAt,
      remainingMs: ctx.getRemainingMs(),
      isPaused: ctx.paused,
      currentWord: this.currentWord,
      requiredPrefix: this.requiredPrefix,
      usedWordsCount: this.usedWords.size,
      recentWords: this.recentWords,
      aliveCount: ctx.getConnectedParticipants().filter((p) => !p.isEliminated).length,
      roundSubmissionsCount: this.submissions.size,
      roundSummary: this.roundSummary,
    };
  }
}

class DrawAndGuessPlugin {
  constructor() {
    this.gameType = 'draw_guess';
    this.roundNumber = 0;
    this.totalRounds = 4;
    this.artistId = 0;
    this.artistNickname = '';
    this.artistOrder = [];
    this.secretWord = 'Con mèo';
    this.normalizedSecret = 'con mèo';
    this.categoryHint = 'Động vật';
    this.textHint = 'Thú cưng bắt chuột';
    this.revealedIndices = new Set();
    this.solvedUsers = new Map();
    this.strokeHistory = [];
    this.deck = [];
    this.roundStartedAt = 0;
    this.roundDurationMs = 45000;
    this.roundSummary = null;
  }

  onStart(ctx) {
    this.roundNumber = 0;
    this.totalRounds = Math.max(1, Number(ctx.settings.totalRounds) || 4);
    for (const p of ctx.getParticipants()) {
      ctx.setEliminated(p.userId, false);
      p.hasGuessedDrawing = false;
    }
    this.artistOrder = ctx.getConnectedParticipants().map((p) => p.userId);
    const items = loadApprovedGameContents('draw_guess', ctx.settings.category).filter((x) => x.word);
    this.deck = (
      items.length >= 2
        ? items
        : [
            { word: 'Con mèo', category: 'Động vật', hint: 'Thú cưng bắt chuột' },
            { word: 'Bánh mì', category: 'Ẩm thực', hint: 'Món ăn đường phố Việt Nam' },
            { word: 'Cầu vồng', category: 'Thiên nhiên', hint: '7 sắc màu sau cơn mưa' },
          ]
    ).sort(() => Math.random() - 0.5);

    ctx.sendSystemChat('Vẽ hình đoán từ bắt đầu! Quan sát nét vẽ vector và gõ dự đoán vào khung chat!');
    this.nextRound(ctx);
  }

  nextRound(ctx) {
    this.roundNumber += 1;
    this.solvedUsers.clear();
    this.revealedIndices.clear();
    this.strokeHistory = [];
    this.roundSummary = null;
    for (const p of ctx.getParticipants()) p.hasGuessedDrawing = false;

    const connected = ctx.getConnectedParticipants();
    const pickId = this.artistOrder[(this.roundNumber - 1) % Math.max(1, this.artistOrder.length)];
    const artist = ctx.getParticipant(pickId) || connected[0] || { userId: 0, nickname: 'Họa sĩ' };
    this.artistId = artist.userId;
    this.artistNickname = artist.nickname;

    const prompt = this.deck[(this.roundNumber - 1) % this.deck.length];
    this.secretWord = prompt.word;
    this.normalizedSecret = normalizeVietnamesePhrase(prompt.word);
    this.categoryHint = prompt.category || 'Chung';
    this.textHint = prompt.hint || '';

    const sec = Math.min(60, Math.max(15, Number(ctx.settings.turnDurationSec) || 45));
    this.roundDurationMs = sec * 1000;
    this.roundStartedAt = Date.now();

    ctx.emitToRoom('canvas:clear', {});
    ctx.emitToUser(this.artistId, 'draw:secret_word', {
      word: this.secretWord,
      category: this.categoryHint,
      hint: this.textHint,
    });
    ctx.sendSystemChat(`Vòng ${this.roundNumber}: "${this.artistNickname}" đang làm Họa sĩ! Chủ đề: ${this.categoryHint}.`);
    ctx.startRoundTimer(sec, () => this.evaluateRound(ctx));
    ctx.broadcastGameState();
  }

  onPlayerInput(ctx, userId, payload) {
    if (payload?.guess) this.checkGuess(ctx, userId, String(payload.guess));
  }

  handleChatMessage(ctx, userId, text) {
    if (userId === this.artistId || this.solvedUsers.has(userId)) {
      return { intercepted: false, solvedChannelOnly: true };
    }
    return { intercepted: this.checkGuess(ctx, userId, text) };
  }

  checkGuess(ctx, userId, rawGuess) {
    if (userId === this.artistId || this.solvedUsers.has(userId) || this.roundSummary) return false;
    const p = ctx.getParticipant(userId);
    if (!p) return false;

    const norm = normalizeVietnamesePhrase(rawGuess);
    if (!norm) return false;

    if (norm === this.normalizedSecret) {
      const elapsed = Math.max(0, Date.now() - this.roundStartedAt);
      const speedRatio = Math.max(0.25, 1 - elapsed / this.roundDurationMs);
      const decay = Math.max(0.5, 1 - this.solvedUsers.size * 0.06);
      const pts = Math.round(250 * speedRatio * decay);

      ctx.addScore(userId, pts, { incrementStreak: true });
      if (this.artistId) ctx.addScore(this.artistId, 30);
      p.hasGuessedDrawing = true;
      this.solvedUsers.set(userId, { nickname: p.nickname, pointsAdded: pts });

      ctx.emitToUser(userId, 'draw:guessed_correct', { word: this.secretWord, pointsAdded: pts });
      ctx.sendSystemChat(`${p.nickname} đã đoán chính xác từ khóa! (+${pts} điểm)`, 'correct_guess');
      ctx.broadcastGameState();

      const guessers = ctx.getConnectedParticipants().filter((x) => x.userId !== this.artistId);
      if (guessers.length > 0 && guessers.every((x) => this.solvedUsers.has(x.userId))) {
        this.evaluateRound(ctx);
      }
      return true;
    }

    const strip = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd');
    if (strip(norm) === strip(this.normalizedSecret)) {
      ctx.emitToUser(userId, 'room:chat_message', {
        id: `close_${Date.now()}`,
        userId: 0,
        nickname: 'Hệ thống',
        text: `"${rawGuess}" rất gần đúng rồi! Kiểm tra lại dấu tiếng Việt nhé!`,
        type: 'close_guess',
      });
      return true;
    }
    return false;
  }

  handleCanvasBatch(ctx, userId, strokes) {
    if (userId !== this.artistId || this.roundSummary) return;
    const clean = strokes.slice(0, 120).map((s) => ({
      x: Math.max(0, Math.min(1, Number(s.x) || 0)),
      y: Math.max(0, Math.min(1, Number(s.y) || 0)),
      px: Math.max(0, Math.min(1, Number(s.px) || 0)),
      py: Math.max(0, Math.min(1, Number(s.py) || 0)),
      color: String(s.color || '#FFFFFF').slice(0, 20),
      size: Math.max(1, Math.min(36, Number(s.size) || 4)),
      tool: s.tool === 'eraser' ? 'eraser' : 'pen',
    }));
    if (!clean.length) return;
    if (this.strokeHistory.length < 4000) this.strokeHistory.push(...clean);
    ctx.emitToRoomExcept(userId, 'canvas:stroke_batch', { strokes: clean });
  }

  handleCanvasClear(ctx, userId) {
    if (userId !== this.artistId || this.roundSummary) return;
    this.strokeHistory = [];
    ctx.emitToRoom('canvas:clear', {});
  }

  onPlayerJoinOrReconnect(ctx, userId) {
    if (this.strokeHistory.length > 0) {
      ctx.emitToUser(userId, 'canvas:history', { strokes: this.strokeHistory });
    }
    if (userId === this.artistId) {
      ctx.emitToUser(userId, 'draw:secret_word', {
        word: this.secretWord,
        category: this.categoryHint,
        hint: this.textHint,
      });
    }
  }

  onTimerTick(ctx, remainingMs) {
    const ratio = remainingMs / Math.max(1, this.roundDurationMs);
    const positions = Array.from(this.secretWord)
      .map((c, i) => (c !== ' ' ? i : -1))
      .filter((i) => i >= 0);
    if (ratio <= 0.5 && this.revealedIndices.size === 0 && positions.length >= 3) {
      this.revealedIndices.add(positions[0]);
      ctx.broadcastGameState();
    }
  }

  evaluateRound(ctx) {
    const solved = Array.from(this.solvedUsers.values());
    this.roundSummary = {
      title: `Từ khóa của họa sĩ ${this.artistNickname}`,
      correctAnswer: this.secretWord.toUpperCase(),
      explanation: `Gợi ý: ${this.textHint} • ${solved.length} người đoán đúng!`,
      fastestPlayers: solved.slice(0, 3),
    };
    ctx.enterRoundSummary(4000, () => {
      if (this.roundNumber >= this.totalRounds) ctx.finishMatch();
      else this.nextRound(ctx);
    });
  }

  onEnd() {
    this.strokeHistory = [];
    this.solvedUsers.clear();
  }

  getPublicView(ctx) {
    const chars = Array.from(this.secretWord);
    const maskedWord = chars
      .map((ch, idx) => (ch === ' ' ? '   ' : this.revealedIndices.has(idx) ? ch : '_'))
      .join(' ');
    const words = this.secretWord.trim().split(/\s+/);
    return {
      gameType: this.gameType,
      roundNumber: this.roundNumber,
      totalRounds: this.totalRounds,
      roundEndsAt: ctx.roundEndsAt,
      remainingMs: ctx.getRemainingMs(),
      isPaused: ctx.paused,
      artistId: this.artistId,
      artistNickname: this.artistNickname,
      maskedWord,
      wordLengthInfo: `${words.length} tiếng`,
      categoryHint: this.categoryHint,
      guessedCount: this.solvedUsers.size,
      roundSummary: this.roundSummary,
    };
  }
}

class TrueOrFalseBlitzPlugin {
  constructor() {
    this.gameType = 'true_false';
    this.roundNumber = 0;
    this.totalRounds = 5;
    this.deck = [];
    this.currentQuestion = null;
    this.answers = new Map();
    this.roundStartedAt = 0;
    this.roundDurationMs = 10000;
    this.roundSummary = null;
  }

  onStart(ctx) {
    this.roundNumber = 0;
    this.totalRounds = Math.max(2, Number(ctx.settings.totalRounds) || 5);
    for (const p of ctx.getParticipants()) ctx.setEliminated(p.userId, false);
    const items = loadApprovedGameContents('true_false', ctx.settings.category).filter((x) => x.statement);
    this.deck = (
      items.length >= 2
        ? items
        : [
            {
              statement: 'Cá mập không có bất kỳ khúc xương cứng nào trong cơ thể.',
              isTrue: true,
              explanation: 'Toàn bộ khung cơ thể cá mập cấu tạo từ sụn nhẹ và linh hoạt.',
              category: 'Sinh học',
              factTag: 'Đại dương',
            },
            {
              statement: 'Nước sôi ở nhiệt độ cao hơn 100°C trên đỉnh núi Everest.',
              isTrue: false,
              explanation: 'Áp suất khí quyển thấp khiến nước trên đỉnh Everest sôi ở khoảng 70°C.',
              category: 'Vật lý',
              factTag: 'Khoa học',
            },
          ]
    ).sort(() => Math.random() - 0.5);

    ctx.sendSystemChat('Thật hay Giả Blitz bắt đầu! Trả lời đúng liên tiếp để nhân điểm Combo Streak!');
    this.nextRound(ctx);
  }

  nextRound(ctx) {
    this.roundNumber += 1;
    this.answers.clear();
    this.roundSummary = null;
    this.currentQuestion = this.deck[(this.roundNumber - 1) % this.deck.length];
    const sec = Math.min(30, Math.max(8, Number(ctx.settings.turnDurationSec) || 10));
    this.roundDurationMs = sec * 1000;
    this.roundStartedAt = Date.now();
    ctx.startRoundTimer(sec, () => this.evaluateRound(ctx));
    ctx.broadcastGameState();
  }

  onPlayerInput(ctx, userId, payload) {
    if (this.roundSummary || this.answers.has(userId) || typeof payload?.choice !== 'boolean') return;
    const p = ctx.getParticipant(userId);
    if (!p) return;

    this.answers.set(userId, {
      userId,
      nickname: p.nickname,
      choice: payload.choice,
      submittedAt: Date.now(),
    });
    ctx.emitToUser(userId, 'game:input_result', {
      ok: true,
      lockedChoice: payload.choice,
      message: `Đã khóa phương án: ${payload.choice ? 'THẬT' : 'GIẢ'}`,
    });

    if (ctx.getConnectedParticipants().length <= 50 || this.answers.size % 25 === 0) {
      ctx.broadcastGameState();
    }

    const connected = ctx.getConnectedParticipants();
    if (connected.length > 0 && connected.every((x) => this.answers.has(x.userId))) {
      this.evaluateRound(ctx);
    }
  }

  onTimerTick() {}

  evaluateRound(ctx) {
    const ordered = Array.from(this.answers.values()).sort((a, b) => a.submittedAt - b.submittedAt);
    const rewarded = [];
    const answeredIds = new Set();

    for (const ans of ordered) {
      answeredIds.add(ans.userId);
      const p = ctx.getParticipant(ans.userId);
      if (!p) continue;
      if (ans.choice === Boolean(this.currentQuestion.isTrue)) {
        const elapsed = Math.max(0, ans.submittedAt - this.roundStartedAt);
        const speed = Math.max(0.2, 1 - elapsed / this.roundDurationMs);
        const nextStreak = p.streakCount + 1;
        const mult = 1 + Math.min(2.0, (nextStreak - 1) * 0.25);
        const pts = Math.round((100 + 100 * speed) * mult);
        ctx.addScore(ans.userId, pts, { incrementStreak: true });
        rewarded.push({ nickname: `${ans.nickname} (x${mult.toFixed(2)})`, pointsAdded: pts });
      } else {
        ctx.addScore(ans.userId, 0, { resetStreak: true });
      }
    }

    for (const p of ctx.getConnectedParticipants()) {
      if (!answeredIds.has(p.userId) && p.streakCount > 0) {
        ctx.addScore(p.userId, 0, { resetStreak: true });
      }
    }

    this.roundSummary = {
      title: `Đáp án: ${this.currentQuestion.isTrue ? 'THẬT (ĐÚNG)' : 'GIẢ (SAI)'}`,
      correctAnswer: this.currentQuestion.isTrue ? 'THẬT' : 'GIẢ',
      explanation: this.currentQuestion.explanation,
      fastestPlayers: rewarded.slice(0, 3),
    };

    ctx.enterRoundSummary(4200, () => {
      if (this.roundNumber >= this.totalRounds) ctx.finishMatch();
      else this.nextRound(ctx);
    });
  }

  onEnd() {
    this.answers.clear();
  }

  getPublicView(ctx) {
    return {
      gameType: this.gameType,
      roundNumber: this.roundNumber,
      totalRounds: this.totalRounds,
      roundEndsAt: ctx.roundEndsAt,
      remainingMs: ctx.getRemainingMs(),
      isPaused: ctx.paused,
      statement: this.currentQuestion?.statement || '',
      factTag: this.currentQuestion?.factTag || '',
      category: this.currentQuestion?.category || '',
      totalResponses: this.answers.size,
      roundSummary: this.roundSummary,
    };
  }
}

class WordScramblePlugin {
  constructor() {
    this.gameType = 'word_scramble';
    this.roundNumber = 0;
    this.totalRounds = 5;
    this.deck = [];
    this.currentItem = null;
    this.scrambledLetters = [];
    this.solved = new Map();
    this.roundStartedAt = 0;
    this.roundDurationMs = 20000;
    this.roundSummary = null;
  }

  onStart(ctx) {
    this.roundNumber = 0;
    this.totalRounds = Math.max(2, Number(ctx.settings.totalRounds) || 5);
    for (const p of ctx.getParticipants()) ctx.setEliminated(p.userId, false);
    const items = loadApprovedGameContents('word_scramble', ctx.settings.category).filter((x) => x.phrase);
    this.deck = (
      items.length >= 2
        ? items
        : [
            { phrase: 'trí tuệ nhân tạo', category: 'Công nghệ', hint: 'Mô phỏng tư duy con người (4 tiếng)' },
            { phrase: 'vịnh hạ long', category: 'Địa danh', hint: 'Di sản thiên nhiên tại Quảng Ninh (3 tiếng)' },
          ]
    ).sort(() => Math.random() - 0.5);

    ctx.sendSystemChat('Plugin Mở rộng "Vua Tiếng Việt" khởi động! Giải mã các chữ cái bị xáo trộn!');
    this.nextRound(ctx);
  }

  nextRound(ctx) {
    this.roundNumber += 1;
    this.solved.clear();
    this.roundSummary = null;
    this.currentItem = this.deck[(this.roundNumber - 1) % this.deck.length];
    const chars = Array.from(this.currentItem.phrase.replace(/\s+/g, '').toUpperCase());
    for (let i = chars.length - 1; i > 0; i--) {
      const j = Math.floor(Math.random() * (i + 1));
      [chars[i], chars[j]] = [chars[j], chars[i]];
    }
    this.scrambledLetters = chars;

    const sec = Math.min(45, Math.max(10, Number(ctx.settings.turnDurationSec) || 20));
    this.roundDurationMs = sec * 1000;
    this.roundStartedAt = Date.now();
    ctx.startRoundTimer(sec, () => this.evaluateRound(ctx));
    ctx.broadcastGameState();
  }

  onPlayerInput(ctx, userId, payload) {
    if (this.roundSummary || this.solved.has(userId)) return;
    const p = ctx.getParticipant(userId);
    if (!p) return;

    const ans = normalizeVietnamesePhrase(payload?.answer || '');
    const target = normalizeVietnamesePhrase(this.currentItem.phrase);
    if (ans !== target) {
      ctx.emitToUser(userId, 'game:input_result', {
        ok: false,
        reason: 'Chưa đúng! Hãy xem kỹ gợi ý và thử lại nhé.',
      });
      return;
    }

    const elapsed = Math.max(0, Date.now() - this.roundStartedAt);
    const speed = Math.max(0.25, 1 - elapsed / this.roundDurationMs);
    const pts = Math.round(150 + 150 * speed);
    ctx.addScore(userId, pts, { incrementStreak: true });
    this.solved.set(userId, { nickname: p.nickname, pointsAdded: pts });
    ctx.emitToUser(userId, 'game:input_result', {
      ok: true,
      message: `Xuất sắc! +${pts} điểm`,
    });
    ctx.broadcastGameState();

    const connected = ctx.getConnectedParticipants();
    if (connected.length > 0 && connected.every((x) => this.solved.has(x.userId))) {
      this.evaluateRound(ctx);
    }
  }

  onTimerTick() {}

  evaluateRound(ctx) {
    const winners = Array.from(this.solved.values());
    this.roundSummary = {
      title: 'Đáp án Vua Tiếng Việt',
      correctAnswer: this.currentItem.phrase.toUpperCase(),
      explanation: `${this.currentItem.hint} • ${winners.length} người giải thành công.`,
      fastestPlayers: winners.slice(0, 3),
    };
    ctx.enterRoundSummary(3800, () => {
      if (this.roundNumber >= this.totalRounds) ctx.finishMatch();
      else this.nextRound(ctx);
    });
  }

  onEnd() {
    this.solved.clear();
  }

  getPublicView(ctx) {
    return {
      gameType: this.gameType,
      roundNumber: this.roundNumber,
      totalRounds: this.totalRounds,
      roundEndsAt: ctx.roundEndsAt,
      remainingMs: ctx.getRemainingMs(),
      isPaused: ctx.paused,
      scrambledLetters: this.scrambledLetters,
      scrambleHint: this.currentItem?.hint || '',
      category: this.currentItem?.category || '',
      totalResponses: this.solved.size,
      roundSummary: this.roundSummary,
    };
  }
}

const PLUGIN_FACTORIES = {
  word_chain: () => new WordChainArenaPlugin(),
  draw_guess: () => new DrawAndGuessPlugin(),
  true_false: () => new TrueOrFalseBlitzPlugin(),
  word_scramble: () => new WordScramblePlugin(),
};

// ============================================================================
// 7. Room State Machine, 1.5s Leaderboard Throttling & Auto Host Failover
// ============================================================================
const LEADERBOARD_THROTTLE_MS = 1500;

class RealtimeRoom {
  constructor(dbRow, onLobbyChange) {
    this.roomId = Number(dbRow.id);
    this.roomCode = String(dbRow.room_code).toUpperCase();
    this.name = String(dbRow.name);
    this.hostId = Number(dbRow.host_id);
    const hostUser = getLaravelUser(this.hostId);
    this.hostNickname = hostUser ? hostUser.nickname : 'Chủ phòng';
    this.gameType = String(dbRow.game_type || 'word_chain');
    this.status = 'WAITING';
    this.isPrivate = Boolean(dbRow.is_private);
    this.settings = JSON.parse(String(dbRow.settings_json || '{}'));
    this.onLobbyChange = onLobbyChange;

    this.participants = new Map();
    this.userConnections = new Map();
    this.kickedIds = new Set();

    this.plugin = null;
    this.roundEndsAt = 0;
    this.paused = false;
    this.pausedRemainingMs = 0;
    this.expireCb = null;
    this.roundTimer = null;
    this.tickTimer = null;
    this.summaryTimer = null;
    this.failoverTimer = null;
    this.matchStartedAt = 0;
    this.podium = [];

    // 1.5s Throttling Counters
    this.lbDirty = false;
    this.lbTimer = null;
    this.lastLbSentAt = 0;
    this.leaderboardBroadcastCount = 0;
    this.stateTimer = null;
  }

  join(conn) {
    const user = conn.user;
    if (this.kickedIds.has(user.id)) {
      return { ok: false, error: 'Bạn đã bị Chủ phòng mời rời khỏi phòng này.' };
    }
    const existing = this.participants.get(user.id);
    if (!existing && this.settings.unlimitedPlayers === false && this.settings.maxPlayers) {
      if (this.getConnectedParticipants().length >= Number(this.settings.maxPlayers)) {
        return { ok: false, error: 'Phòng chơi đã đạt số người tối đa.' };
      }
    }

    const set = this.userConnections.get(user.id) || new Set();
    set.add(conn);
    this.userConnections.set(user.id, set);

    if (existing) {
      existing.isConnected = true;
      existing.nickname = user.nickname;
      existing.avatarUrl = user.avatarUrl;
      existing.level = user.level;
    } else {
      this.participants.set(user.id, {
        userId: user.id,
        username: user.username,
        nickname: user.nickname,
        avatarUrl: user.avatarUrl,
        level: user.level,
        currentScore: 0,
        streakCount: 0,
        isEliminated: false,
        isConnected: true,
        hasGuessedDrawing: false,
        joinedAt: Date.now(),
      });
      try {
        sqlite
          .prepare(
            `INSERT INTO room_participants (room_id, user_id, current_score, streak_count, is_eliminated, joined_at)
             VALUES (?, ?, 0, 0, 0, datetime('now'))
             ON CONFLICT(room_id, user_id) DO NOTHING`
          )
          .run(this.roomId, user.id);
      } catch {}
    }

    const currHost = this.participants.get(this.hostId);
    if (!currHost || !currHost.isConnected) {
      this.promoteNextHost();
    }

    this.plugin?.onPlayerJoinOrReconnect?.(this, user.id);
    this.scheduleLeaderboardBroadcast();
    this.broadcastMeta();
    this.onLobbyChange?.();
    return { ok: true };
  }

  leave(conn, immediate = false) {
    const uid = conn.user.id;
    const set = this.userConnections.get(uid);
    if (set) {
      set.delete(conn);
      if (set.size === 0) this.userConnections.delete(uid);
    }
    if ((this.userConnections.get(uid)?.size || 0) > 0 && !immediate) return;

    const p = this.participants.get(uid);
    if (!p) return;

    if (immediate) {
      this.participants.delete(uid);
      this.userConnections.delete(uid);
      try {
        sqlite.prepare('DELETE FROM room_participants WHERE room_id = ? AND user_id = ?').run(this.roomId, uid);
      } catch {}
    } else {
      p.isConnected = false;
    }

    if (uid === this.hostId && this.getConnectedParticipants().length > 0) {
      if (immediate) {
        this.promoteNextHost();
      } else {
        if (this.failoverTimer) clearTimeout(this.failoverTimer);
        this.failoverTimer = setTimeout(() => {
          const h = this.participants.get(this.hostId);
          if (!h || !h.isConnected) this.promoteNextHost();
        }, 1800);
      }
    }

    this.broadcastMeta();
    this.onLobbyChange?.();
  }

  promoteNextHost() {
    const connected = this.getConnectedParticipants().sort((a, b) => a.joinedAt - b.joinedAt);
    if (!connected.length) return;
    const next = connected[0];
    if (next.userId === this.hostId) return;
    this.hostId = next.userId;
    this.hostNickname = next.nickname;
    try {
      sqlite.prepare('UPDATE rooms SET host_id = ? WHERE id = ?').run(this.hostId, this.roomId);
    } catch {}
    this.sendSystemChat(`Chủ phòng cũ mất kết nối. Quyền Chủ phòng tự động chuyển cho "${this.hostNickname}"!`);
    this.broadcastMeta();
    this.onLobbyChange?.();
  }

  startMatch(requesterId) {
    if (requesterId !== this.hostId) return { ok: false, error: 'Chỉ Chủ phòng mới có quyền bắt đầu.' };
    this.clearTimers();
    for (const p of this.participants.values()) {
      p.currentScore = 0;
      p.streakCount = 0;
      p.isEliminated = false;
      p.hasGuessedDrawing = false;
    }
    this.podium = [];
    this.status = 'PLAYING';
    this.paused = false;
    this.matchStartedAt = Date.now();

    const factory = PLUGIN_FACTORIES[this.gameType] || PLUGIN_FACTORIES.word_chain;
    this.plugin = factory();
    try {
      sqlite.prepare("UPDATE rooms SET status = 'PLAYING' WHERE id = ?").run(this.roomId);
    } catch {}

    this.plugin.onStart(this);
    this.scheduleLeaderboardBroadcast(true);
    this.broadcastSnapshot();
    this.onLobbyChange?.();
    return { ok: true };
  }

  togglePause(requesterId) {
    if (requesterId !== this.hostId || this.status !== 'PLAYING') return { ok: false };
    if (!this.paused) {
      this.paused = true;
      this.pausedRemainingMs = Math.max(500, this.roundEndsAt - Date.now());
      if (this.roundTimer) clearTimeout(this.roundTimer);
      if (this.tickTimer) clearInterval(this.tickTimer);
      this.sendSystemChat('Chủ phòng đã tạm dừng vòng đấu.');
    } else {
      this.paused = false;
      if (this.expireCb) this.startRoundTimer(this.pausedRemainingMs / 1000, this.expireCb);
      this.sendSystemChat('Vòng đấu tiếp tục!');
    }
    this.broadcastGameState();
    return { ok: true };
  }

  updateRoom(requesterId, payload) {
    if (requesterId !== this.hostId) return { ok: false };
    const oldGame = this.gameType;
    if (payload.gameType && PLUGIN_FACTORIES[payload.gameType]) {
      this.gameType = payload.gameType;
    }
    if (payload.settings) {
      this.settings = {
        ...this.settings,
        ...payload.settings,
      };
    }
    if (payload.gameType && (this.status !== 'WAITING' || oldGame !== this.gameType)) {
      this.clearTimers();
      this.plugin?.onEnd(this);
      this.plugin = null;
      this.status = 'WAITING';
      this.podium = [];
      this.sendSystemChat(`Chủ phòng đã đổi trò chơi sang "${this.gameType}". Tất cả người chơi giữ nguyên kết nối!`);
    }
    try {
      sqlite
        .prepare('UPDATE rooms SET game_type = ?, status = ?, settings_json = ? WHERE id = ?')
        .run(this.gameType, this.status, JSON.stringify(this.settings), this.roomId);
    } catch {}
    this.broadcastSnapshot();
    this.onLobbyChange?.();
    return { ok: true };
  }

  kickPlayer(requesterId, targetId) {
    if (requesterId !== this.hostId || targetId === this.hostId) return { ok: false };
    const target = this.participants.get(targetId);
    if (!target) return { ok: false };
    this.kickedIds.add(targetId);
    this.emitToUser(targetId, 'room:kicked', { reason: 'Chủ phòng đã mời bạn rời khỏi phòng chơi.' });
    const conns = this.userConnections.get(targetId);
    if (conns) {
      for (const c of conns) c.roomCode = null;
    }
    this.userConnections.delete(targetId);
    this.participants.delete(targetId);
    this.sendSystemChat(`"${target.nickname}" đã bị Chủ phòng mời rời phòng.`);
    this.scheduleLeaderboardBroadcast(true);
    this.broadcastMeta();
    return { ok: true };
  }

  transferHost(requesterId, targetId) {
    if (requesterId !== this.hostId) return { ok: false };
    const target = this.participants.get(targetId);
    if (!target || !target.isConnected) return { ok: false };
    this.hostId = target.userId;
    this.hostNickname = target.nickname;
    try {
      sqlite.prepare('UPDATE rooms SET host_id = ? WHERE id = ?').run(this.hostId, this.roomId);
    } catch {}
    this.sendSystemChat(`Quyền Chủ phòng đã được chuyển cho "${this.hostNickname}".`);
    this.broadcastMeta();
    return { ok: true };
  }

  getParticipants() {
    return Array.from(this.participants.values());
  }

  getConnectedParticipants() {
    return Array.from(this.participants.values()).filter((p) => p.isConnected);
  }

  getParticipant(uid) {
    return this.participants.get(uid);
  }

  addScore(uid, delta, opts = {}) {
    const p = this.participants.get(uid);
    if (!p) return 0;
    p.currentScore = Math.max(0, p.currentScore + delta);
    if (opts.incrementStreak) p.streakCount += 1;
    if (opts.resetStreak) p.streakCount = 0;
    this.scheduleLeaderboardBroadcast();
    return p.currentScore;
  }

  setEliminated(uid, val) {
    const p = this.participants.get(uid);
    if (p) {
      p.isEliminated = val;
      this.scheduleLeaderboardBroadcast();
    }
  }

  startRoundTimer(sec, onExpire) {
    if (this.roundTimer) clearTimeout(this.roundTimer);
    if (this.tickTimer) clearInterval(this.tickTimer);
    this.status = 'PLAYING';
    this.paused = false;
    this.expireCb = onExpire;
    const ms = Math.round(sec * 1000);
    this.roundEndsAt = Date.now() + ms;
    this.roundTimer = setTimeout(() => {
      this.roundTimer = null;
      if (this.tickTimer) clearInterval(this.tickTimer);
      onExpire();
    }, ms);
    this.tickTimer = setInterval(() => {
      this.plugin?.onTimerTick?.(this, Math.max(0, this.roundEndsAt - Date.now()));
    }, 1000);
  }

  getRemainingMs() {
    return this.paused ? this.pausedRemainingMs : Math.max(0, this.roundEndsAt - Date.now());
  }

  enterRoundSummary(ms, onNext) {
    if (this.roundTimer) clearTimeout(this.roundTimer);
    if (this.tickTimer) clearInterval(this.tickTimer);
    this.status = 'ROUND_SUMMARY';
    this.roundEndsAt = Date.now() + ms;
    this.scheduleLeaderboardBroadcast(true);
    this.broadcastSnapshot();
    this.summaryTimer = setTimeout(() => {
      this.summaryTimer = null;
      onNext();
    }, ms);
  }

  finishMatch() {
    this.clearTimers();
    this.status = 'FINISHED';
    this.plugin?.onEnd(this);

    const ranked = this.computeLeaderboard();
    this.podium = ranked.slice(0, 3);
    const winner = this.podium[0] || null;
    const durationSec = Math.max(1, Math.round((Date.now() - this.matchStartedAt) / 1000));

    // Persist directly to Laravel's match_histories & users tables!
    try {
      sqlite
        .prepare(
          `INSERT INTO match_histories (room_id, room_code, game_type, winner_id, top_players_json, player_count, duration_sec, ended_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, datetime('now'))`
        )
        .run(
          this.roomId,
          this.roomCode,
          this.gameType,
          winner ? winner.userId : null,
          JSON.stringify(ranked.slice(0, 10)),
          this.participants.size,
          durationSec
        );

      const updateUserStmt = sqlite.prepare(
        'UPDATE users SET xp = ?, level = ?, total_score = total_score + ?, wins_count = wins_count + ? WHERE id = ?'
      );
      for (const item of ranked) {
        if (item.score > 0 || ranked.length <= 25) {
          const u = getLaravelUser(item.userId);
          if (!u) continue;
          const isWin = winner && item.userId === winner.userId && item.score > 0 ? 1 : 0;
          const nextXp = u.xp + Math.round(45 + item.score * 0.2 + (isWin ? 80 : 0));
          const nextLvl = computeLevelFromXp(nextXp);
          updateUserStmt.run(nextXp, nextLvl, item.score, isWin, item.userId);
        }
      }
      sqlite.prepare("UPDATE rooms SET status = 'FINISHED' WHERE id = ?").run(this.roomId);
    } catch (e) {
      console.error('[RealtimeRoom] DB persist error:', e.message);
    }

    this.sendSystemChat(
      winner
        ? `Ván đấu kết thúc! Quán quân: "${winner.nickname}" (${winner.score} điểm)!`
        : 'Ván đấu đã kết thúc!'
    );
    this.scheduleLeaderboardBroadcast(true);
    this.broadcastSnapshot();
    this.onLobbyChange?.();
  }

  scheduleLeaderboardBroadcast(immediate = false) {
    this.lbDirty = true;
    const now = Date.now();
    if (immediate || now - this.lastLbSentAt >= LEADERBOARD_THROTTLE_MS) {
      this.flushLeaderboard();
      return;
    }
    if (!this.lbTimer) {
      const wait = Math.max(50, LEADERBOARD_THROTTLE_MS - (now - this.lastLbSentAt));
      this.lbTimer = setTimeout(() => {
        this.lbTimer = null;
        if (this.lbDirty) this.flushLeaderboard();
      }, wait);
    }
  }

  flushLeaderboard() {
    this.lbDirty = false;
    this.lastLbSentAt = Date.now();
    this.leaderboardBroadcastCount += 1;
    const top10 = this.computeLeaderboard().slice(0, 10);
    const payload = {
      topLeaderboard: top10,
      participantCount: this.participants.size,
      onlineCount: this.getConnectedParticipants().length,
    };
    this.emitToRoom('room:leaderboard_top10', payload);
    cacheSync.setRoomState(this.roomCode, { status: this.status, gameType: this.gameType, ...payload });
  }

  computeLeaderboard() {
    return Array.from(this.participants.values())
      .sort((a, b) => b.currentScore - a.currentScore || (a.isEliminated ? 1 : -1))
      .map((p, i) => ({
        rank: i + 1,
        userId: p.userId,
        nickname: p.nickname,
        avatarUrl: p.avatarUrl,
        score: p.currentScore,
        streakCount: p.streakCount,
        isEliminated: p.isEliminated,
      }));
  }

  handleChat(userId, rawText) {
    const p = this.participants.get(userId);
    const text = String(rawText || '').trim().slice(0, 180);
    if (!p || !text) return;

    if (this.status === 'PLAYING' && this.plugin?.handleChatMessage) {
      const res = this.plugin.handleChatMessage(this, userId, text);
      if (res.intercepted) return;
      if (res.solvedChannelOnly) {
        const artistId = this.plugin.artistId;
        for (const [uid, state] of this.participants.entries()) {
          if (state.hasGuessedDrawing || uid === artistId) {
            this.emitToUser(uid, 'room:chat_message', {
              id: `sol_${Date.now()}_${Math.random()}`,
              userId: p.userId,
              nickname: p.nickname,
              text,
              type: 'solved_only',
            });
          }
        }
        return;
      }
    }

    this.emitToRoom('room:chat_message', {
      id: `msg_${Date.now()}_${Math.random()}`,
      userId: p.userId,
      nickname: p.nickname,
      text,
      type: 'chat',
    });
  }

  broadcastGameState() {
    if (this.stateTimer) return;
    this.stateTimer = setTimeout(() => {
      this.stateTimer = null;
      this.emitToRoom('game:state_update', {
        status: this.status,
        gameView: this.plugin ? this.plugin.getPublicView(this) : null,
      });
    }, 100);
  }

  broadcastMeta() {
    this.emitToRoom('room:meta_update', {
      hostId: this.hostId,
      hostNickname: this.hostNickname,
      gameType: this.gameType,
      status: this.status,
      settings: this.settings,
      participantCount: this.participants.size,
      onlineCount: this.getConnectedParticipants().length,
      participantsSample: this.getConnectedParticipants().slice(0, 60),
    });
  }

  broadcastSnapshot() {
    this.emitToRoom('room:snapshot', this.toSnapshot());
  }

  sendSystemChat(text, type = 'system') {
    this.emitToRoom('room:chat_message', {
      id: `sys_${Date.now()}_${Math.random()}`,
      userId: 0,
      nickname: 'Hệ thống',
      text,
      type,
    });
  }

  emitToRoom(event, data) {
    const frame = encodeWsFrame(JSON.stringify({ event, data }));
    for (const conns of this.userConnections.values()) {
      for (const c of conns) c.sendRawFrame(frame);
    }
  }

  emitToRoomExcept(excludeUid, event, data) {
    const frame = encodeWsFrame(JSON.stringify({ event, data }));
    for (const [uid, conns] of this.userConnections.entries()) {
      if (uid === excludeUid) continue;
      for (const c of conns) c.sendRawFrame(frame);
    }
  }

  emitToUser(uid, event, data) {
    const conns = this.userConnections.get(uid);
    if (!conns) return;
    for (const c of conns) c.sendEvent(event, data);
  }

  toSnapshot() {
    return {
      id: this.roomId,
      roomCode: this.roomCode,
      name: this.name,
      hostId: this.hostId,
      hostNickname: this.hostNickname,
      gameType: this.gameType,
      status: this.status,
      isPrivate: this.isPrivate,
      settings: this.settings,
      participantCount: this.participants.size,
      onlineCount: this.getConnectedParticipants().length,
      topLeaderboard: this.computeLeaderboard().slice(0, 10),
      participantsSample: this.getConnectedParticipants().slice(0, 60),
      gameView: this.plugin ? this.plugin.getPublicView(this) : null,
      podium: this.podium,
    };
  }

  toLobbySummary() {
    return {
      roomCode: this.roomCode,
      name: this.name,
      hostNickname: this.hostNickname,
      gameType: this.gameType,
      status: this.status,
      isPrivate: this.isPrivate,
      onlineCount: this.getConnectedParticipants().length,
      unlimitedPlayers: this.settings.unlimitedPlayers !== false,
    };
  }

  clearTimers() {
    if (this.roundTimer) clearTimeout(this.roundTimer);
    if (this.tickTimer) clearInterval(this.tickTimer);
    if (this.summaryTimer) clearTimeout(this.summaryTimer);
    if (this.lbTimer) clearTimeout(this.lbTimer);
    if (this.stateTimer) clearTimeout(this.stateTimer);
    this.roundTimer = null;
    this.tickTimer = null;
    this.summaryTimer = null;
    this.lbTimer = null;
    this.stateTimer = null;
  }
}

// ============================================================================
// 8. HTTP + WebSocket Server Bootstrap
// ============================================================================
const activeRooms = new Map();
const allConnections = new Set();

function getOrLoadRoom(roomCode) {
  const code = String(roomCode || '').trim().toUpperCase();
  if (activeRooms.has(code)) return activeRooms.get(code);
  const row = getLaravelRoomRow(code);
  if (!row) return null;
  const room = new RealtimeRoom(row, broadcastLobbyRooms);
  activeRooms.set(code, room);
  return room;
}

function listPublicRooms() {
  try {
    const dbRows = sqlite
      .prepare("SELECT room_code FROM rooms WHERE is_private = 0 AND status != 'CLOSED' ORDER BY id DESC LIMIT 40")
      .all();
    for (const r of dbRows) getOrLoadRoom(r.room_code);
  } catch {}

  const list = [];
  for (const room of activeRooms.values()) {
    if (!room.isPrivate) list.push(room.toLobbySummary());
  }
  return list;
}

function broadcastLobbyRooms() {
  const payload = { rooms: listPublicRooms() };
  for (const c of allConnections) {
    if (c.inLobby) c.sendEvent('lobby:rooms_updated', payload);
  }
}

const server = http.createServer((req, res) => {
  res.setHeader('Access-Control-Allow-Origin', '*');
  res.setHeader('Content-Type', 'application/json');

  if (req.url === '/internal/metrics') {
    res.end(
      JSON.stringify({
        status: 'ok',
        activeRooms: activeRooms.size,
        connectedSockets: allConnections.size,
        syncMode: cacheSync.mode,
        dictionaryWords: dictionary.wordsSet.size,
      })
    );
    return;
  }

  if (req.method === 'POST' && req.url === '/internal/kick-banned') {
    let body = '';
    req.on('data', (c) => (body += c));
    req.on('end', () => {
      try {
        const { userId, reason } = JSON.parse(body || '{}');
        for (const c of allConnections) {
          if (c.user.id === Number(userId)) {
            c.sendEvent('auth:banned', { reason: reason || 'Tài khoản bị khóa bởi Admin' });
            c.close();
          }
        }
      } catch {}
      res.end(JSON.stringify({ ok: true }));
    });
    return;
  }

  if (req.method === 'POST' && req.url === '/internal/reload-dictionary') {
    reloadApprovedCommunityWords();
    res.end(JSON.stringify({ ok: true, words: dictionary.wordsSet.size }));
    return;
  }

  res.end(JSON.stringify({ service: 'PartyVerse Laravel Realtime WebSocket Engine', wsPort: WS_PORT }));
});

server.on('upgrade', (req, socket) => {
  const url = new URL(req.url || '/', `http://${req.headers.host || 'localhost'}`);
  const token = url.searchParams.get('token') || '';
  const userId = verifyLaravelRealtimeTicket(token);

  if (!userId) {
    socket.write('HTTP/1.1 401 Unauthorized\r\n\r\n');
    socket.destroy();
    return;
  }

  const user = getLaravelUser(userId);
  if (!user || user.isBanned) {
    socket.write('HTTP/1.1 403 Forbidden\r\n\r\n');
    socket.destroy();
    return;
  }

  const wsKey = req.headers['sec-websocket-key'];
  if (!wsKey) {
    socket.destroy();
    return;
  }

  const acceptKey = crypto.createHash('sha1').update(wsKey + WS_GUID).digest('base64');
  socket.write(
    [
      'HTTP/1.1 101 Switching Protocols',
      'Upgrade: websocket',
      'Connection: Upgrade',
      `Sec-WebSocket-Accept: ${acceptKey}`,
      '\r\n',
    ].join('\r\n')
  );

  const client = new WsClientConnection(socket, user);
  allConnections.add(client);

  client.onMessage = (packet) => {
    const { event, data, reqId } = packet || {};
    const replyAck = (resPayload) => {
      if (reqId) client.sendEvent('ack', { reqId, ...resPayload });
    };

    if (event === 'lobby:subscribe') {
      client.inLobby = true;
      client.sendEvent('lobby:rooms_updated', { rooms: listPublicRooms() });
      return;
    }

    if (event === 'room:join') {
      const room = getOrLoadRoom(data?.roomCode);
      if (!room) {
        replyAck({ ok: false, error: 'Không tìm thấy mã phòng chơi này.' });
        return;
      }
      if (client.roomCode && client.roomCode !== room.roomCode) {
        activeRooms.get(client.roomCode)?.leave(client, true);
      }
      const res = room.join(client);
      if (!res.ok) {
        replyAck(res);
        return;
      }
      client.roomCode = room.roomCode;
      const snapshot = room.toSnapshot();
      client.sendEvent('room:snapshot', snapshot);
      replyAck({ ok: true, snapshot });
      return;
    }

    if (!client.roomCode) return;
    const room = activeRooms.get(client.roomCode);
    if (!room) return;

    switch (event) {
      case 'host:start_match':
        replyAck(room.startMatch(client.user.id));
        break;
      case 'host:toggle_pause':
        replyAck(room.togglePause(client.user.id));
        break;
      case 'host:update_room':
        replyAck(room.updateRoom(client.user.id, data || {}));
        break;
      case 'host:kick_player':
        replyAck(room.kickPlayer(client.user.id, Number(data?.targetUserId)));
        break;
      case 'host:transfer_host':
        replyAck(room.transferHost(client.user.id, Number(data?.targetUserId)));
        break;
      case 'game:input':
        if (!inputLimiter.allow(`in:${client.user.id}`)) {
          client.sendEvent('game:input_result', { ok: false, reason: 'Thao tác quá nhanh!' });
          return;
        }
        if (room.status === 'PLAYING' && !room.paused && room.plugin) {
          room.plugin.onPlayerInput(room, client.user.id, data || {});
        }
        break;
      case 'room:chat':
        if (!chatLimiter.allow(`chat:${client.user.id}`)) return;
        room.handleChat(client.user.id, data?.text || '');
        break;
      case 'canvas:stroke_batch':
        if (!canvasLimiter.allow(`cv:${client.user.id}`)) return;
        if (Array.isArray(data?.strokes)) {
          room.plugin?.handleCanvasBatch?.(room, client.user.id, data.strokes);
        }
        break;
      case 'canvas:clear':
        room.plugin?.handleCanvasClear?.(room, client.user.id);
        break;
    }
  };

  client.onClose = () => {
    allConnections.delete(client);
    if (client.roomCode) {
      activeRooms.get(client.roomCode)?.leave(client, false);
    }
  };
});

export async function startRealtimeServer(port = WS_PORT) {
  await cacheSync.tryConnectRedis();
  return new Promise((resolve) => {
    server.listen(port, '0.0.0.0', () => {
      const addr = server.address();
      const actualPort = typeof addr === 'object' && addr ? addr.port : port;
      console.log(`[PartyVerse Realtime] WebSocket Server listening on ws://127.0.0.1:${actualPort} (Sync: ${cacheSync.mode})`);
      resolve({ server, port: actualPort, activeRooms });
    });
  });
}

if (import.meta.url === `file:///${process.argv[1]?.replace(/\\/g, '/')}`) {
  startRealtimeServer();
}
