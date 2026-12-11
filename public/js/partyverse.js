const root = document.querySelector('#game-root');

if (root) {
    const stateUrl = root.dataset.stateUrl;
    const actionUrl = root.dataset.actionUrl;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const userId = Number(document.body.dataset.userId ?? 0);
    const elements = {
        eyebrow: document.querySelector('#stage-eyebrow'),
        title: document.querySelector('#stage-title'),
        timer: document.querySelector('#timer-value'),
        message: document.querySelector('#game-message'),
        prompt: document.querySelector('#game-prompt'),
        hint: document.querySelector('#prompt-hint'),
        promptForm: document.querySelector('#prompt-form'),
        promptInput: document.querySelector('#prompt-input'),
        promptAnswer: document.querySelector('#prompt-answer'),
        answerForm: document.querySelector('#answer-form'),
        answerInput: document.querySelector('#answer-input'),
        choices: document.querySelector('#choice-buttons'),
        artistTools: document.querySelector('#artist-tools'),
        canvasViewer: document.querySelector('#canvas-viewer'),
        roundLabel: document.querySelector('#round-label'),
        roundProgress: document.querySelector('#round-progress'),
        startForm: document.querySelector('#start-form'),
        controlForm: document.querySelector('#control-form'),
        finishedLink: document.querySelector('#finished-link'),
        players: document.querySelector('#player-list'),
        playerCount: document.querySelector('#player-count'),
        scores: document.querySelector('#score-list'),
        chat: document.querySelector('#chat-messages'),
        artistCanvas: document.querySelector('#draw-canvas'),
        viewerCanvas: document.querySelector('#viewer-canvas'),
        chatForm: document.querySelector('#chat-form'),
    };

    let latest = null;
    let lastStrokeCount = -1;
    let drawing = false;
    let currentStroke = null;
    let strokeQueue = [];
    let pollBusy = false;

    const titleFor = (type) => ({
        word_chain: 'Nối từ đấu trường',
        draw_guess: 'Vẽ hình đoán từ',
        true_false: 'Thật hay Giả',
        word_scramble: 'Vua Tiếng Việt',
        quick_quiz: 'Đố vui tốc độ',
        emoji_guess: 'Giải mã Emoji',
        spy_game: 'Ai là gián điệp?',
    })[type] ?? 'Mini-game PartyVerse';

    function addText(parent, tag, className, value) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        node.textContent = value ?? '';
        parent.append(node);
        return node;
    }

    function drawStrokes(canvas, strokes) {
        if (!canvas || canvas.hidden) return;
        const ratio = window.devicePixelRatio || 1;
        const width = canvas.clientWidth;
        const height = canvas.clientHeight;
        if (!width || !height) return;
        if (canvas.width !== Math.round(width * ratio) || canvas.height !== Math.round(height * ratio)) {
            canvas.width = Math.round(width * ratio);
            canvas.height = Math.round(height * ratio);
        }
        const context = canvas.getContext('2d');
        context.setTransform(ratio, 0, 0, ratio, 0, 0);
        context.clearRect(0, 0, width, height);
        for (const stroke of strokes ?? []) {
            if (!stroke.points?.length) continue;
            context.beginPath();
            context.strokeStyle = stroke.color;
            context.lineWidth = stroke.width;
            context.lineCap = 'round';
            context.lineJoin = 'round';
            stroke.points.forEach((point, index) => {
                const x = point.x * width;
                const y = point.y * height;
                if (index === 0) context.moveTo(x, y);
                else context.lineTo(x, y);
            });
            context.stroke();
        }
    }

    function setPrompt(type, state, isArtist) {
        if (type === 'word_chain') {
            elements.prompt.textContent = state.word_start ? `Từ gốc: ${state.word_start}` : 'Chờ chủ phòng bắt đầu';
            const last = state.word_start?.trim().split(/\s+/).at(-1) ?? '';
            elements.hint.textContent = last ? `Đáp án cần bắt đầu bằng “${last}”. Mỗi người có một lượt.` : 'Nối một từ tiếng Việt có nghĩa.';
        } else if (type === 'true_false') {
            elements.prompt.textContent = state.phase === 'pose' ? 'Đang chờ người chơi ra mệnh đề' : (state.question ?? 'Mệnh đề đang được chuẩn bị');
            elements.hint.textContent = state.phase === 'pose' ? 'Người đến lượt sẽ viết một mệnh đề cho người kế tiếp.' : 'Đọc mệnh đề rồi chọn Thật hoặc Giả.';
        } else if (type === 'quick_quiz') {
            elements.prompt.textContent = state.question ?? 'Câu hỏi đang được chuẩn bị';
            elements.hint.textContent = state.custom_answer
                ? 'Câu hỏi do nhóm tạo. Nhập đáp án; sai thì thử lại đến khi hết giờ.'
                : 'Cả phòng cùng trả lời. Sai thì thử lại; đúng sẽ được ghi điểm.';
        } else if (type === 'emoji_guess') {
            elements.prompt.textContent = state.emoji ?? '🧩';
            elements.hint.textContent = 'Cả phòng cùng đoán. Nếu sai, bạn vẫn được thử lại đến khi hết giờ.';
        } else if (type === 'draw_guess') {
            elements.prompt.textContent = isArtist ? `Từ bí mật: ${state.answer ?? ''}` : 'Họa sĩ đang vẽ…';
            elements.hint.textContent = isArtist ? 'Vẽ gợi ý để cả phòng đoán.' : 'Nhập đáp án bạn nghĩ họa sĩ đang vẽ.';
        } else if (type === 'spy_game') {
            elements.prompt.textContent = state.my_word ? `Từ của bạn: ${state.my_word}` : 'Bạn đã bị loại khỏi vòng này.';
            elements.hint.textContent = state.is_spy
                ? 'Bạn là gián điệp. Hãy đưa gợi ý như thể bạn biết từ chung.'
                : 'Hãy mô tả từ của bạn mà không nói thẳng từ đó.';
        } else {
            elements.prompt.textContent = state.scrambled ?? 'Chờ chủ phòng bắt đầu';
            elements.hint.textContent = 'Đoán từ quen thuộc. Chữ cái đầu đã được giữ đúng vị trí.';
        }
    }

    function setChat(messages) {
        const previous = elements.chat.scrollTop + elements.chat.clientHeight >= elements.chat.scrollHeight - 20;
        elements.chat.replaceChildren();
        if (!messages?.length) {
            addText(elements.chat, 'p', 'chat-empty', 'Tin nhắn và hoạt động trong phòng sẽ hiện tại đây.');
            return;
        }
        messages.slice(-50).forEach((message) => {
            const line = document.createElement('div');
            line.className = 'chat-line';
            addText(line, 'strong', '', message.name);
            addText(line, 'time', '', message.time);
            addText(line, 'span', '', message.text);
            elements.chat.append(line);
        });
        if (previous) elements.chat.scrollTop = elements.chat.scrollHeight;
    }

    function setPlayers(players) {
        elements.playerCount.textContent = String(players.length);
        elements.players.replaceChildren();
        players.forEach((player) => {
            const row = document.createElement('div');
            row.className = 'player-row';
            addText(row, 'span', 'avatar', player.name.slice(0, 1).toUpperCase());
            const identity = document.createElement('div');
            addText(identity, 'strong', '', player.name);
            addText(identity, 'small', '', `@${player.username}`);
            row.append(identity);
            if (player.id === latest.room.host_id) addText(row, 'span', 'host-badge', 'HOST');
            if (player.eliminated) addText(row, 'span', 'host-badge', 'LOẠI');
            if (latest.room.is_host && player.id !== latest.room.host_id) {
                const kickForm = document.createElement('form');
                kickForm.method = 'POST';
                kickForm.action = root.dataset.kickUrl.replace('USER_ID', String(player.id));
                const csrfInput = document.createElement('input');
                csrfInput.type = 'hidden';
                csrfInput.name = '_token';
                csrfInput.value = csrf;
                kickForm.append(csrfInput);
                addText(kickForm, 'button', 'kick-player', 'Kích').type = 'submit';
                row.append(kickForm);
            }
            elements.players.append(row);
        });
    }

    function setScores(players) {
        elements.scores.replaceChildren();
        if (!players.length) {
            addText(elements.scores, 'p', 'muted-copy', 'Điểm số sẽ cập nhật trong ván.');
            return;
        }
        players.slice(0, 10).forEach((player, index) => {
            const row = document.createElement('div');
            row.className = 'score-row';
            addText(row, 'span', 'score-rank', String(index + 1).padStart(2, '0'));
            addText(row, 'span', '', player.name);
            addText(row, 'b', '', Number(player.score).toLocaleString('vi-VN'));
            elements.scores.append(row);
        });
    }

    function render(data) {
        const previousHostStatus = latest?.room.is_host;
        if (latest && previousHostStatus !== data.room.is_host) {
            window.location.reload();
            return;
        }
        latest = data;
        const { room, state, participant } = data;
        const type = room.game_type;
        const status = room.status;
        const artist = type === 'draw_guess' && state.artist_id === participant.user_id;
        const spyGame = type === 'spy_game';
        const activePlayer = data.players.find((player) => player.id === room.active_player_id);
        const isActivePlayer = room.active_player_id === participant.user_id;
        const spyClueTurn = spyGame && state.phase === 'clue' && isActivePlayer;
        const spyVoteTurn = spyGame && state.phase === 'vote' && !state.my_voted;
        elements.chat?.classList.toggle('chat-messages-expanded', spyGame && state.phase === 'vote');
        const turnBased = type === 'word_chain';
        const customQuickQuiz = type === 'quick_quiz' && state.custom_answer === true;
        const posingTrueFalse = type === 'true_false' && state.phase === 'pose';
        const isTrueFalseAuthor = type === 'true_false' && state.question_author_id === participant.user_id;
        const feedback = state.my_feedback;
        const answered = Boolean(state.my_submitted)
            || Boolean(state.submissions?.[String(participant.user_id)])
            || Boolean(state.answered?.[String(participant.user_id)])
            || Boolean(state.solved?.[String(participant.user_id)])
            || (state.guessed ?? []).includes(participant.user_id);

        elements.choices.classList.toggle('quiz-choice-buttons', type === 'quick_quiz');
        if (spyGame) {
            elements.choices.replaceChildren();
            if (state.phase === 'vote') {
                data.players.filter((player) => !player.eliminated && player.id !== participant.user_id).forEach((player) => {
                    const button = addText(elements.choices, 'button', 'button button-outline quiz-choice', `Bỏ phiếu: ${player.name}`);
                    button.type = 'button';
                    button.dataset.vote = String(player.id);
                });
            }
        } else if (['true_false', 'quick_quiz'].includes(type)) {
            elements.choices.replaceChildren();
            const options = type === 'true_false'
                ? [{ label: 'THẬT', value: 'true' }, { label: 'GIẢ', value: 'false' }]
                : (state.options ?? []).map((label, value) => ({ label, value: String(value) }));
            options.forEach((option, index) => {
                const button = addText(elements.choices, 'button', `button ${index % 2 ? 'button-false' : 'button-true'} quiz-choice`, option.label);
                button.type = 'button';
                button.dataset.answer = option.value;
            });
        }

        elements.title.textContent = status === 'waiting' ? 'Mọi người đã sẵn sàng chưa?' : titleFor(type);
        elements.eyebrow.textContent = ({ waiting: 'PHÒNG CHỜ', playing: `VÒNG ${room.round}`, round_summary: 'TỔNG KẾT LƯỢT', finished: 'KẾT THÚC VÁN' })[status] ?? 'PARTYVERSE';
        elements.roundLabel.textContent = `Vòng ${room.round} / ${room.rounds}`;
        elements.roundProgress.style.width = `${Math.min(100, (room.round / Math.max(1, room.rounds)) * 100)}%`;
        if (elements.startForm) elements.startForm.hidden = !room.can_start || status !== 'waiting';
        if (elements.controlForm) {
            elements.controlForm.hidden = !room.is_host || !['playing', 'paused'].includes(status);
            elements.controlForm.action = status === 'paused' ? elements.controlForm.dataset.resumeUrl : elements.controlForm.dataset.pauseUrl;
            elements.controlForm.querySelector('button').textContent = status === 'paused' ? 'Tiếp tục ván' : 'Tạm dừng';
        }
        if (elements.chatForm) elements.chatForm.hidden = status !== 'playing';
        if (elements.promptForm) elements.promptForm.hidden = true;
        const startButton = elements.startForm?.querySelector('button');
        if (startButton) startButton.innerHTML = 'Bắt đầu ván <span>→</span>';
        elements.finishedLink.hidden = status !== 'finished';
        elements.timer.parentElement.hidden = status !== 'playing';

        if (status === 'waiting') {
            elements.message.textContent = room.is_host
                ? (spyGame ? 'Trò này cần ít nhất ba người. Mời thêm bạn rồi bắt đầu nhé.' : 'Bạn là chủ phòng. Bắt đầu khi có ít nhất hai người chơi.')
                : 'Chờ chủ phòng bắt đầu ván chơi.';
            elements.prompt.textContent = 'Chờ chủ phòng bắt đầu';
            elements.hint.textContent = 'Chia sẻ mã phòng để bạn bè cùng tham gia.';
        } else if (status === 'playing' || status === 'paused') {
            setPrompt(type, state, artist);
            if (status === 'paused') {
                elements.message.textContent = 'Chủ phòng đã tạm dừng ván.';
            } else if (feedback) {
                elements.message.textContent = feedback.message;
            } else if (participant.eliminated) {
                elements.message.textContent = 'Bạn đã bị loại ở vòng này. Theo dõi điểm số và cổ vũ mọi người nhé.';
            } else if (answered) {
                elements.message.textContent = 'Đã nhận câu trả lời đúng của bạn.';
            } else if (turnBased && !isActivePlayer) {
                elements.message.textContent = `Đang đến lượt ${activePlayer?.name ?? 'người chơi tiếp theo'}. Chờ lượt của bạn nhé.`;
            } else if (posingTrueFalse) {
                elements.message.textContent = isTrueFalseAuthor
                    ? 'Đến lượt bạn viết mệnh đề Thật/Giả cho người kế tiếp.'
                    : `Đang chờ ${activePlayer?.name ?? 'người chơi'} ra mệnh đề.`;
            } else if (type === 'true_false' && isTrueFalseAuthor) {
                elements.message.textContent = 'Bạn đã ra đề. Chờ những người còn lại trả lời.';
            } else if (type === 'true_false') {
                elements.message.textContent = 'Cả phòng cùng trả lời mệnh đề này.';
            } else if (type === 'draw_guess' && artist) {
                elements.message.textContent = 'Bạn đang vẽ; những người còn lại cùng đoán.';
            } else if (spyGame) {
                if (participant.eliminated) {
                    elements.message.textContent = 'Bạn đã bị loại. Hãy theo dõi và cổ vũ những người còn lại.';
                } else if (state.phase === 'clue' && isActivePlayer) {
                    elements.message.textContent = `Đến lượt bạn đưa gợi ý (${state.clues_count}/${state.alive_count}).`;
                } else if (state.phase === 'clue' || state.phase === 'clue_transition') {
                    elements.message.textContent = `Đang chờ ${activePlayer?.name ?? 'người chơi tiếp theo'} đưa gợi ý.`;
                } else if (state.phase === 'vote') {
                    elements.message.textContent = state.my_voted
                        ? `Đã ghi nhận lá phiếu. Đang chờ mọi người (${state.votes_count}/${state.alive_count}).`
                        : `Thảo luận rồi chọn một người bị nghi là gián điệp (${state.votes_count}/${state.alive_count} đã bỏ phiếu).`;
                }
            } else {
                elements.message.textContent = turnBased
                    ? 'Đến lượt bạn! Hoàn thành thử thách trước khi hết giờ.'
                    : 'Cả phòng cùng trả lời trước khi đồng hồ về 0.';
            }
            elements.promptForm.hidden = status !== 'playing' || !posingTrueFalse || !isActivePlayer || participant.eliminated;
            elements.answerInput.placeholder = spyGame ? 'Viết gợi ý ngắn, không nói thẳng từ' : (customQuickQuiz ? 'Nhập đáp án của bạn' : 'Nhập câu trả lời');
            const answerButton = elements.answerForm.querySelector('button');
            if (answerButton) answerButton.textContent = spyGame ? 'Gửi gợi ý' : 'Gửi đáp án';
            elements.answerForm.hidden = status !== 'playing' || (spyGame
                ? !spyClueTurn || state.my_clue_submitted || participant.eliminated
                : type === 'true_false' || (type === 'quick_quiz' && !customQuickQuiz) || (type === 'draw_guess' && artist) || (turnBased && !isActivePlayer) || answered || participant.eliminated);
            elements.choices.hidden = status !== 'playing' || (spyGame
                ? !spyVoteTurn || participant.eliminated
                : !['true_false', 'quick_quiz'].includes(type) || (type === 'true_false' && (state.phase !== 'answer' || isTrueFalseAuthor)) || (type === 'quick_quiz' && customQuickQuiz) || (turnBased && !isActivePlayer) || answered || participant.eliminated);
            elements.artistTools.hidden = status !== 'playing' || type !== 'draw_guess' || !artist;
            elements.canvasViewer.hidden = type !== 'draw_guess' || artist;
            if (type === 'draw_guess') {
                drawStrokes(artist ? elements.artistCanvas : elements.viewerCanvas, state.strokes ?? []);
                lastStrokeCount = (state.strokes ?? []).length;
            } else {
                lastStrokeCount = -1;
            }
        } else {
            elements.answerForm.hidden = true;
            elements.choices.hidden = true;
            if (elements.promptForm) elements.promptForm.hidden = true;
            elements.artistTools.hidden = true;
            elements.canvasViewer.hidden = true;
            const hasAnswer = state.answer !== undefined && state.answer !== null;
            const answerLabel = type === 'true_false' ? (state.answer ? 'Thật' : 'Giả') : state.answer;
            elements.prompt.textContent = status === 'finished'
                ? `Ván đấu đã kết thúc${hasAnswer ? ` · Đáp án: ${answerLabel}` : ''}`
                : (hasAnswer ? `Đáp án: ${answerLabel}` : 'Kết quả vòng chơi');
            if (status === 'finished') {
                if (spyGame && state.spy_result) {
                    const spyResult = state.spy_result;
                    elements.prompt.textContent = `Đã hoàn thành ${spyResult.rounds_played} vòng!`;
                    elements.hint.textContent = `Gián điệp vòng cuối: ${spyResult.spy_name} · Từ chung: ${spyResult.common_word} · Từ gián điệp: ${spyResult.spy_word}`;
                    elements.message.textContent = `Người có tổng điểm cao nhất: ${spyResult.winner_name ?? 'Chưa xác định'}.`;
                } else {
                    elements.hint.textContent = 'Điểm đã được cộng vào hồ sơ của người chơi.';
                    elements.message.textContent = state.my_feedback?.message ?? 'Cảm ơn mọi người đã cùng chơi!';
                }
            } else {
                const seconds = Math.max(0, Math.ceil((Date.parse(state.next_round_at) - Date.now()) / 1000));
                if (spyGame) {
                    const eliminated = data.players.find((player) => player.id === state.cycle_result?.eliminated_id);
                    const cycleResult = state.cycle_result;
                    elements.prompt.textContent = eliminated ? `${eliminated.name} đã bị loại.` : 'Phiếu hòa, chưa có ai bị loại.';
                    elements.hint.textContent = cycleResult?.winning_side === 'players'
                        ? `Đã tìm ra gián điệp ${cycleResult.spy_name}. Cả nhóm được 100 điểm mỗi người.`
                        : (cycleResult?.winning_side === 'spy'
                            ? `Gián điệp ${cycleResult.spy_name} thắng vòng này và được 200 điểm.`
                            : 'Phiếu hòa, vòng này không có điểm thưởng.');
                    elements.message.textContent = state.my_feedback
                        ? `${state.my_feedback.message} Vòng tiếp theo sau ${seconds} giây.`
                        : `Vòng tiếp theo sau ${seconds} giây.`;
                } else {
                    elements.hint.textContent = 'Lượt tiếp theo tự chuyển sang người chơi kế tiếp.';
                    elements.message.textContent = state.my_feedback
                        ? `${state.my_feedback.message} Thử thách tiếp theo bắt đầu sau ${seconds} giây.`
                        : `Thử thách tiếp theo tự bắt đầu sau ${seconds} giây.`;
                }
            }
        }

        const deadline = state.deadline ? Date.parse(state.deadline) : 0;
        const remaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        elements.timer.textContent = String(remaining).padStart(2, '0');
        if (state.results?.length) {
            setScores(state.results.map((player) => ({ ...player, username: '' })));
        } else {
            setScores(data.players);
        }
        setPlayers(data.players);
        setChat(state.messages ?? []);
        elements.message.classList.toggle('feedback-correct', state.my_feedback?.correct === true);
        elements.message.classList.toggle('feedback-wrong', state.my_feedback?.correct === false);
    }

    async function getState() {
        if (pollBusy) return;
        pollBusy = true;
        try {
            const response = await fetch(stateUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (response.status === 403) {
                window.location.href = '/lobby';
                return;
            }
            if (!response.ok) throw new Error('Không thể đồng bộ phòng chơi.');
            render(await response.json());
        } catch (error) {
            elements.message.textContent = error.message;
        } finally {
            pollBusy = false;
        }
    }

    async function send(payload) {
        const response = await fetch(actionUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(payload),
        });
        const data = await response.json();
        if (!response.ok) {
            const message = Object.values(data.errors ?? {}).flat()[0] ?? data.message ?? 'Thao tác chưa được gửi.';
            elements.message.textContent = message;
            return;
        }
        render(data);
    }

    elements.answerForm?.addEventListener('submit', (event) => {
        event.preventDefault();
        const answer = elements.answerInput.value.trim();
        if (!answer) return;
        send(latest?.room.game_type === 'spy_game'
            ? { action: 'clue', clue: answer }
            : { action: 'answer', answer });
        elements.answerInput.value = '';
    });
    elements.promptForm?.addEventListener('submit', (event) => {
        event.preventDefault();
        const statement = elements.promptInput.value.trim();
        if (statement.length < 5) return;
        send({ action: 'pose', statement, answer: elements.promptAnswer.value });
        elements.promptInput.value = '';
    });
    elements.choices?.addEventListener('click', (event) => {
        const voteButton = event.target.closest('button[data-vote]');
        if (voteButton && elements.choices.contains(voteButton)) {
            send({ action: 'vote', target_id: Number(voteButton.dataset.vote) });
            return;
        }
        const button = event.target.closest('button[data-answer]');
        if (button && elements.choices.contains(button)) {
            send({ action: 'answer', answer: button.dataset.answer });
        }
    });
    document.querySelector('#chat-form')?.addEventListener('submit', (event) => {
        event.preventDefault();
        const input = document.querySelector('#chat-input');
        const message = input.value.trim();
        if (!message) return;
        send({ action: 'chat', message });
        input.value = '';
    });
    document.querySelector('[data-copy]')?.addEventListener('click', async (event) => {
        const button = event.currentTarget;
        try {
            await navigator.clipboard.writeText(button.dataset.copy);
            button.textContent = 'Đã sao chép';
            window.setTimeout(() => { button.textContent = 'Sao chép'; }, 1800);
        } catch {
            button.textContent = button.dataset.copy;
        }
    });

    if (elements.artistCanvas) {
        const position = (event) => {
            const bounds = elements.artistCanvas.getBoundingClientRect();
            return { x: (event.clientX - bounds.left) / bounds.width, y: (event.clientY - bounds.top) / bounds.height };
        };
        elements.artistCanvas.addEventListener('pointerdown', (event) => {
            if (!latest?.room.is_host && !latest?.state.artist_id) return;
            if (latest?.state.artist_id !== latest?.participant.user_id) return;
            drawing = true;
            elements.artistCanvas.setPointerCapture(event.pointerId);
            currentStroke = { color: document.querySelector('#brush-color').value, width: Number(document.querySelector('#brush-size').value), points: [position(event)] };
        });
        elements.artistCanvas.addEventListener('pointermove', (event) => {
            if (!drawing || !currentStroke) return;
            if (currentStroke.points.length >= 120) {
                currentStroke.points = currentStroke.points.filter((_, index) => index % 2 === 0);
            }
            currentStroke.points.push(position(event));
            drawStrokes(elements.artistCanvas, [...(latest?.state.strokes ?? []), currentStroke]);
        });
        const finishStroke = () => {
            if (!drawing || !currentStroke) return;
            drawing = false;
            strokeQueue.push(currentStroke);
            currentStroke = null;
        };
        elements.artistCanvas.addEventListener('pointerup', finishStroke);
        elements.artistCanvas.addEventListener('pointercancel', finishStroke);
        window.setInterval(() => {
            if (strokeQueue.length && latest?.room.status === 'playing') {
                const strokes = strokeQueue.splice(0, 120);
                send({ action: 'stroke', strokes });
            }
        }, 50);
    }

    getState();
    window.setInterval(getState, 1400);
    window.setInterval(() => {
        if (latest?.state.deadline && latest.room.status === 'playing') {
            const seconds = Math.max(0, Math.ceil((Date.parse(latest.state.deadline) - Date.now()) / 1000));
            elements.timer.textContent = String(seconds).padStart(2, '0');
        }
    }, 250);
}
