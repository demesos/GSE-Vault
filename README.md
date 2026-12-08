# GSE Vault

A quick self-hosting system for games and other HTML productions when itch.io would be too much. It is barebone: no versioning, voting, browsing or selling. Upload an HTML file or ZIP and get a link.

Made for small releases, e.g. for [OHGJ](https://onehourgamejam.com/) or [Jam de la loose](https://jamdelaloose.fr/?page=main), and for events in the [Game Studies and Engineering (GSE) master](https://www.aau.at/en/studien/master-game-studies-and-engineering/) at Uni Klagenfurt. Plain PHP, files only: no database, no build step.

## Features

- **Uploads:** drop a single `.html` file or a `.zip` (up to 25 MB, 100 MB unpacked, 1000 files). ZIPs are checked for path traversal, symlinks, server-side code and zip bombs.
- **Productions:** title, URL slug, credits (role + names) and notes. You can replace the files later and keep the link.
- **Timed release:** set a release date. Until then visitors see a countdown, and the owner gets a private preview link.
- **Trash with undo:** deleted productions stay recoverable for 24 hours, deleted users for 30 days.
- **Quotas:** per-user storage quota (default 1 GB). Live content plus trash may not exceed twice the quota.
- **Invitation only:** admins create accounts; users set their password via an emailed link. On registration they promise to play fair (copyright, law, other people), and the time is stored.
- **Admin area:** user management (roles, quota, suspend, delete), storage overview charts, manual and scheduled backups.
- **Personal emails:** invitations, password resets, email changes and role changes are sent as friendly plain-text mails signed by a real person.
- **Sandboxing:** productions are served with `Content-Security-Policy: sandbox`, so their scripts run in an opaque origin and can't read the vault's cookies or call its API.

### User view
<img src="docs/images/userview.png" alt="User view" width="70%">

### Admin View
<img src="docs/images/adminview.png" alt="Admin view" width="70%">

## Requirements

- Apache 2.4 with `mod_php`, `mod_rewrite` and `mod_headers`
- PHP 8.1 or newer with the `zip` and `mbstring` extensions
- `tar` (for backups) and a working `mail()` / sendmail (e.g. exim or postfix)
- HTTPS (cookies are `Secure`)

## Layout

The code expects its data in the following structure:
s
```
/home/gse-vault/
├── app/        ← this repository
│   ├── public/     web root (index.php front controller, static/ assets)
│   ├── lib/        core, auth, API, serving, mail, UI shell
│   ├── bin/        vault.php (admin CLI), cron.php (housekeeping)
│   └── deploy/     example Apache and cron configuration
├── data/       ← created by you, never web-reachable
│   ├── config.json
│   ├── users.json, settings.json, tokens/, sessions/, staging/, prods/, trash/
└── backups/    ← tar.gz backups of data/
```

Only `app/public` is exposed by Apache.

## Installation

The paths below assume a system user `gse-vault` and the URL prefix `/gse-vault`. Adapt them as needed.

```sh
# 1. system user and code
sudo adduser --disabled-password --gecos "" gse-vault
sudo -u gse-vault git clone <this-repo> /home/gse-vault/app

# 2. data and backup directories: writable by the web server (www-data), group-inherited
sudo mkdir /home/gse-vault/data /home/gse-vault/backups
sudo chown gse-vault:www-data /home/gse-vault/app /home/gse-vault/data /home/gse-vault/backups
sudo chmod 2770 /home/gse-vault/data /home/gse-vault/backups
sudo chown -R gse-vault:www-data /home/gse-vault/app
sudo find /home/gse-vault/app -type d -exec chmod 750 {} + -o -type f -exec chmod 640 {} +
sudo chmod 711 /home/gse-vault

# 3. configuration
sudo cp /home/gse-vault/app/config.example.json /home/gse-vault/data/config.json
sudo chown gse-vault:www-data /home/gse-vault/data/config.json
sudo chmod 660 /home/gse-vault/data/config.json
sudoedit /home/gse-vault/data/config.json

# 4. Apache: include the snippet inside your HTTPS vhost
sudo cp /home/gse-vault/app/deploy/apache-gse-vault.conf /etc/apache2/conf-available/gse-vault.conf
#    then add "Include conf-available/gse-vault.conf" to the <VirtualHost *:443> block
sudo a2enmod rewrite headers
sudo apache2ctl configtest && sudo systemctl reload apache2

# 5. housekeeping (timed releases, trash purge, expired tokens/sessions, backups)
sudo cp /home/gse-vault/app/deploy/gse-vault.cron /etc/cron.d/gse-vault

# 6. create intial admin user (sends the invitation mail and prints the link)
sudo -u www-data php /home/gse-vault/app/bin/vault.php create alex alex@example.org admin "Alex Admin"
```

## Configuration (`data/config.json`)

| Key | Meaning |
|---|---|
| `site_name` | Name shown in the page header, title, emails and production footers |
| `base_path` | URL prefix without trailing slash, e.g. `/gse-vault` (must match the Apache alias) |
| `public_host` | Scheme and host, e.g. `https://vault.example.org` (used in links and the CSP) |
| `mail_from` | Sender address of all emails |
| `mail_from_name` | Sender display name |
| `mail_signature` | Name under the emails ("Have fun and best regards, …") |
| `admin_copy_email` | Address that can receive a Bcc of notification mails (switchable in the admin area) |
| `contact_name` | Whom users should ask for more space or a new invitation, e.g. a first name |
| `footer_note` | Optional text after the site name in the page footer |
| `mail_log_only` | `true` writes mails to `data/mail.log` instead of sending them (for testing) |

Limits such as upload sizes, quota default and token lifetimes are constants at the top of `lib/core.php`.

## Admin CLI

Run as the web server user so file ownership stays consistent:

```sh
sudo -u www-data php bin/vault.php list
sudo -u www-data php bin/vault.php create <username> <email> <user|admin> [name]
sudo -u www-data php bin/vault.php set-email <username> <email>
sudo -u www-data php bin/vault.php invite <username>
```

## Security notes

- Passwords are hashed with bcrypt. Login is constant-time for unknown users and rate-limited, as are password resets and email changes.
- Tokens (invite, reset, remember-me, email confirmation) are stored exclusively as SHA-256 hashes.
- Productions run sandboxed, but they are still arbitrary HTML from your users. Only invite people you trust to some degree, and serve the vault from a host that doesn't share cookies with other sensitive applications.

## License

MIT. See [LICENSE](LICENSE).
