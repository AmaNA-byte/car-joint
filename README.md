# Car Joint

An online car dealership built with PHP and MariaDB. Customers can browse and compare cars, explore them in a 3D showroom, book test drives, hold a car, and buy it online with Paystack or in cash at handover. The dealership also offers a licensing and registration service. Admins manage cars, orders, messages and settings from a simple admin panel.

## Running it locally

1. Install XAMPP (PHP 8.2 and MariaDB) and put this folder in `htdocs`.
2. Create a database called `car_hub` and import the SQL in `database/`, including the migrations.
3. Keep secrets (database login, mail, Paystack keys) in the private `.env` file outside the web root (`xamppfiles/car_hub_private/.env`). Never commit them to the project.
4. Open http://localhost/car_hub%202/

Every page loads `includes/security.php` first. It handles sessions, CSRF tokens, security headers and account checks.

Sources for specifications, photos and 3D models are listed in [REFERENCES.md](REFERENCES.md).

## Project structure

Each page's web address is its file name (e.g. `cars.php` → `/cars.php`).

```
car_hub 2/
├── index.php, cars.php, car-details.php,   Shop pages customers visit
│   compare.php, showroom.php, licensing.php,
│   trade-in.php, book-test-drive.php, …
├── login.php, register.php, login-2fa.php,  Account pages (log in, sign up, passwords)
│   forgot-password.php, reset-password.php, …
├── pages/              About, contact, FAQ, how it works, returns, terms, privacy, 404
├── cart/               Cart, checkout, Paystack payment and order confirmation
├── dashboard/          The customer's account: orders, test drives, profile
├── admin/              Admin panel (cars, catalogue, 3D showroom, orders, users, settings)
├── includes/           Shared PHP: security, layouts, shop helpers, sales rules, email
│   └── vendor/         Third-party code (PHPMailer)
├── config/             Database, email, session and Paystack settings (read from .env)
├── assets/
│   ├── css/            store.css (base) + glass.css / admin-glass.css / auth-glass.css (theme), poppins.css
│   ├── js/             Page scripts; vendor/ holds Motion and the meshopt 3D decoder
│   ├── fonts/          Poppins (self-hosted)
│   ├── images/, videos/
│   └── models/showroom/ 3D cars (.glb, meshopt-compressed with WebP textures)
├── uploads/            Photos added through the admin panel (WebP)
├── database/migrations/ SQL changes, applied in date order
├── cron/               Scheduled jobs (database backup, token clean-up)
└── tools/              One-off developer scripts (not linked from the site)
```

Folders that hold code but no pages (`includes`, `config`, `cron`, `database`, `tools`) are blocked from the web by their own `.htaccess`.

## Images, 3D models and speed

- Photos are WebP. 3D models use meshopt geometry compression and WebP textures, which cut the models from 474 MB to 139 MB with no visible change. Originals are kept outside the web root in `car_hub_private/originals/`.
- `assets/js/model-viewer-setup.js` must load before model-viewer on any page that shows a 3D car, so it can decode the compressed models.
- 3D models are also stored pre-gzipped (`.glb.gz`), and `.htaccess` sends that copy so the server never compresses them on the fly (slow on Render). Run `sh tools/precompress-models.sh` after adding or replacing a model.
- `.htaccess` turns on gzip and browser caching. CSS and JS links end in `?v=N`: raise N after editing a file so visitors get the new version.

## AI usage

This project was built with help from an AI coding assistant (Claude, by Anthropic, used through Claude Code).

**What I did** 
**60%**

- Came up with the idea and decided what the site should do: the features, pages and how customers and admins use them.
- Made the design and business decisions: the look (glass, Apple-style), payment options (Paystack and cash), holds, returns, financing and the licensing service.
- Tested the site in my own browser, found problems and reported them with screenshots, and decided when something was finished.
- Set up the accounts and services: Gmail sending, two-step login, Paystack and hosting.

**What the AI did**
**40%**
- Wrote most of the code from my instructions, including the redesigns, the simplified admin pages, cash payments, the licensing page and the security fixes.
- Debugged problems I reported and ran automated checks of the user and admin features.
- Researched and filled in the car specifications, logging every source in REFERENCES.md.

I reviewed the AI's work by using the site and asking for changes until it worked the way I wanted.

## Hosting

- **Live site:** https://carjoint.onrender.com: a free Render web service built from the `Dockerfile` (pages, files and PHP in one service). Every `git push` to `main` redeploys it.
- **Database:** Aiven for MySQL (free plan), connected over SSL. The live data lives there, not in the local XAMPP database.
- **Secrets:** Render Secret Files `.env` and `aiven-ca.pem`. `docker/start.sh` copies them where PHP can read them at start-up.
- **Health check:** `/health.php` returns `{"ok":true}` when the site and database are up.
- **Free-tier sleep:** Render pauses the site after 15 minutes without visitors. To keep it awake, choose one:
  - On this Mac: `sh tools/keep-awake.sh --install` pings the site every 10 minutes while the Mac is on. Stop it with `--uninstall`.
  - Always on: create a free monitor on cron-job.org or UptimeRobot for `https://carjoint.onrender.com/health.php` every 10 minutes.
