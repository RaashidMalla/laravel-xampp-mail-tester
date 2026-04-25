# 📬 Laravel Mail Tester

A **standalone, zero-config PHP tool** to test SMTP email delivery for your Laravel projects. Drop it next to your Laravel app, and it auto-detects your `.env` — no Artisan commands, no routes, no configuration.

![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4?logo=php&logoColor=white)
![PHPMailer](https://img.shields.io/badge/PHPMailer-7.x-0078D4)
![License](https://img.shields.io/badge/License-MIT-green)

---

## ✨ Features

| Feature | Description |
|---|---|
| 🔍 **Auto-detect `.env`** | Scans sibling folders in `htdocs` and loads SMTP credentials automatically |
| 📤 **Send Test Emails** | Send HTML or plain-text test emails via SMTP with full debug logging |
| 📄 **Template Preview** | Browse, preview, and render your Laravel Blade email templates side-by-side |
| 📝 **Email Logs** | Every sent email is logged as JSON with timestamp, recipient, subject, and SMTP debug trace |
| ⚙️ **Config Panel** | Manually set `.env` path, view all `MAIL_*` and `APP_*` values, and switch between projects |
| 🎨 **Dark UI** | Sleek, developer-friendly dark interface with JetBrains Mono + Syne fonts |
| 🔄 **Multi-Project** | Switch between multiple Laravel projects from the top bar dropdown |

---

## 📸 Screenshots

### Send Email Tab
> Compose and send test emails with live SMTP debug output in the sidebar.

### Templates Tab
> Browse your Blade email templates with source code + rendered preview split view.

### Logs Tab
> View history of all sent test emails with one-click delete.

---

## 🚀 Quick Start

### 1. Clone the repo

```bash
git clone https://github.com/RaashidMalla/laravel-xampp-mail-tester.git
```

### 2. Place it next to your Laravel project

```
htdocs/
├── laravel-xampp-mail-tester/   ← this tool
│   ├── index.php
│   ├── composer.json
│   └── vendor/
└── your-laravel-app/
    ├── .env               ← auto-detected!
    └── ...
```

### 3. Install dependencies

```bash
cd laravel-xampp-mail-tester
composer install
```

### 4. Open in browser

```
http://localhost/laravel-xampp-mail-tester/
```

That's it! Your `.env` SMTP settings are loaded automatically. 🎉

---

## 📋 Requirements

- **PHP** 8.0 or higher
- **Composer** (for PHPMailer dependency)
- A local server environment (XAMPP, Laragon, WAMP, etc.)
- A Laravel project with a `.env` file containing SMTP credentials

---

## 🔧 How It Works

1. **`.env` Discovery** — On load, the tool scans all sibling directories for `.env` files and parses the SMTP configuration (`MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, etc.)

2. **Send via PHPMailer** — Bypasses Laravel's mail system entirely and sends directly through PHPMailer with SMTP debug level 3, so you see every handshake and command.

3. **Template Scanner** — Recursively scans your Laravel project's `resources/views/emails/`, `resources/views/mail/`, and vendor mail directories for `.blade.php`, `.php`, and `.html` templates.

4. **Logging** — Each sent email is saved as a JSON file in the `mail_logs/` directory with the full SMTP debug trace for troubleshooting.

---

## 🗂️ Project Structure

```
laravel-xampp-mail-tester/
├── index.php          # The entire application (single-file PHP)
├── composer.json      # PHPMailer dependency
├── composer.lock      # Locked dependency versions
├── mail_logs/         # Auto-created directory for email logs (gitignored)
├── vendor/            # Composer dependencies (gitignored)
├── .gitignore
└── README.md
```

---

## 📖 Tabs Overview

### 📤 Send Email
- Pre-filled SMTP fields from your `.env`
- Override any field before sending
- Choose HTML or Plain Text format
- Full SMTP debug log in the sidebar

### 📄 Templates
- Lists all Blade email templates from your Laravel project
- Split view: source code (left) + rendered HTML preview (right)
- Delete templates directly from the UI

### 📝 Logs
- Chronological history of sent emails
- Shows recipient, subject, body preview, and timestamp
- Delete individual logs or clear all

### ⚙️ Config
- Manually set the path to any `.env` file
- View auto-detected projects in `htdocs`
- Inspect all `MAIL_*` and `APP_*` environment values

---

## 🤝 Contributing

Contributions are welcome! Feel free to open issues or submit pull requests.

1. Fork the repository
2. Create your feature branch (`git checkout -b feature/amazing-feature`)
3. Commit your changes (`git commit -m 'Add amazing feature'`)
4. Push to the branch (`git push origin feature/amazing-feature`)
5. Open a Pull Request

---

## 📄 License

This project is open-sourced under the [MIT License](LICENSE).

---

## 💡 Tips

- If your Laravel `.env` has `MAIL_MAILER=log`, this tool **ignores** that and sends directly via SMTP.
- Works with **any SMTP provider**: Gmail, Mailgun, SendGrid, Mailtrap, Amazon SES, etc.
- For Gmail, use an [App Password](https://support.google.com/accounts/answer/185833) instead of your regular password.
- The tool supports `SSL`, `TLS/STARTTLS`, and `None` encryption modes.

---

<p align="center">
  <sub>Built with ❤️ for Laravel developers Raashid who just want to know if their emails actually work.</sub>
</p>
