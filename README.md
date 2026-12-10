# PartyVerse

PartyVerse is a Vietnamese party-game web app built with Laravel, Blade, Eloquent, SQLite, and regular browser JavaScript. Players create public or private rooms, invite friends with a six-character code, and play six server-scored mini-games.

## Features

- Email and password registration and login with Laravel sessions, validation, throttling, and password hashing.
- Public room lobby, private invite codes, room settings, host transfer and kick controls, pause and resume, host handoff when the host leaves, rematches in the same room, and open-ended participant counts.
- Six games: Word Chain Arena, Draw & Guess, True or False Blitz, Vua Tiếng Việt, Quick Quiz, and Emoji Guess.
- Optional room-specific Quick Quiz questions entered by the host or imported from a Word `.docx` file.
- Server-side scoring, round timers, answer validation, canvas stroke batching, drawing answer privacy, XP, levels, wins, and match history.
- Player profiles, leaderboard, community content suggestions, admin moderation, player reports, and temporary or permanent account bans.
- Responsive Blade pages and a standalone CSS file. The web app does not need a Node server or a separate realtime service.

## Run locally

Requirements: PHP 8.3+ with SQLite enabled, Composer, and a web browser.

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
New-Item -ItemType File database/database.sqlite -Force
php artisan migrate --seed
php artisan storage:link
php artisan serve
```

Open `http://127.0.0.1:8000`. If `.env` already exists, keep it and run the remaining commands without replacing it.

## Demo accounts

The database seeder creates these local demo accounts:

| Role | Email | Password |
| --- | --- | --- |
| Admin | `admin@partyverse.test` | `Admin@123` |
| Player | `minhanh@partyverse.test` | `Player@123` |
| Player | `hoanglong@partyverse.test` | `Player@123` |
| Player | `thaochi@partyverse.test` | `Player@123` |

For a shared or production environment, replace the demo passwords and configure a production database and HTTPS session settings.

## Realtime behavior

The app keeps game rules and score updates in Laravel. Browser clients poll the room state over authenticated HTTP, and drawing points are sent in small batches. This keeps the project Laravel-only and easy to run locally; very large concurrent rooms need a separate capacity and database review before production deployment.
