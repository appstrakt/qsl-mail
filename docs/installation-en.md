# Install QSL-Mail

This guide follows the code in this repository. New installations use the browser installer. Do not put real passwords or tokens in this document.

## 1. Get the code

The repository is public. A GitHub login is not required:

```bash
git clone https://github.com/appstrakt/qsl-mail.git
```

`gh repo clone` needs `gh auth login`. Use `git clone` if you are not signed in.

Place the folder on the web server, beside or below Wavelog if both run on the same machine. Serve the site over HTTPS. Apache must evaluate `.htaccess` (`AllowOverride`). The document root may be the repository root, `public/`, or a subdirectory.

Make the repository root and `data/` writable by the same user that runs PHP for the website.

## 2. Requirements

The installer checks these before it continues. PHP must match current Wavelog: **PHP 8.2 or newer**. If a local Wavelog installation requires a higher version, that version applies.

Required extensions: `curl`, `gd`, `pdo_sqlite`, `mbstring`, `fileinfo`, `openssl`, `zip`. Token storage also needs `sodium` or `openssl`.

`mysqli` is optional. Without it, mail settings and Wavelog users cannot be read from a local database; values can still be entered by hand.

Wavelog **3.2.6 or newer** is required. QSL-Mail talks to Wavelog only through **API v2**. Create a token that starts with `wl2_` and has these scopes: `qso:read`, `qso:write`, `station:read`, `lookup:read`, `confirmation:read`.

The installer also checks that it can write the configuration directory and `data/`. HTTPS is expected; a local test on localhost may continue with a warning.

## 3. Open the installer

Without `config.toml`, every request opens the installer. Open:

```text
https://your-host/install/
```

Use the public address of this installation, including a subdirectory if the app is not at the site root.

The installer starts in **English**. Choose **Deutsch** at the top if you want German. Then follow the steps in this order.

### Welcome

Read the short introduction and continue.

### Requirements

Fix any failed hard check, reload, and continue only when the required checks pass.

### Wavelog on this server

Say whether Wavelog is on the **same server**.

- **Yes:** enter the relative path from the QSL-Mail folder to Wavelog, for example `../Wavelog`. The installer reads Wavelog only. It can copy the Wavelog address and, if the database is readable, SMTP, QRZ, and HamQTH values. Every copied value stays editable. Nothing is written to Wavelog.
- **No:** continue and enter the Wavelog address by hand.

### Wavelog

Enter the public Wavelog address without a trailing slash. When Wavelog is on this server, the API v2 token may stay empty if the local administrator has no web token. Other users can enter their token after sign-in. A token entered here is checked and stored later in `config.toml`. The token is not read from Wavelog files. When Wavelog is not on this server, the token is still required.

### Users

Choose one:

- **Take the users over from Wavelog.** This needs Wavelog on the same server and a readable database. Wavelog is only read. The users found there are listed in a window with a fixed height and a scrollbar. Accounts with Wavelog `user_type` 99 are shown in red. Each of those administrators has a checkbox: ticked means QSL-Mail administrator, empty means a normal user. The choice stays when going back or forward. QSL-Mail creates those accounts. Wavelog passwords are not copied. A missing token of the local administrator does not block this step.
- **Create local users.** No Wavelog accounts are copied. The start administrator is kept or renamed, and the password must be changed.

This question only decides where the QSL-Mail accounts come from.

### Public address and sign-in

Enter the public HTTPS address of QSL-Mail, including a subdirectory and without a trailing slash. Confirmation links and `/request` use this address.

Choose the default language of the operator pages: English or German.

Choose the later sign-in mode, separate from the users question:

- **Local users:** sign in with a username and password stored in this app.
- **Wavelog accounts:** the administrator signs in with the local name and the password set below. Other users sign in with their Wavelog username and Wavelog password. The personal API v2 token can be entered after sign-in. The owner of the token entered above is also a QSL-Mail administrator, as are the Wavelog administrators kept in the user import.

Both modes close the operator pages without a sign-in.

### Optional services

Each of these may stay empty:

- QRZ, for missing e-mail addresses. QRZ needs the XML subscription.
- HamQTH, for missing e-mail addresses. QRZ is tried first when both are set.
- SMTP, to send cards. Host, port, sender address, and TLS settings are asked when you enable it.
- Reply cards by e-mail. This needs a mailbox, IMAP, and a later scheduled run of `bin/posteingang.php`.

If a same-server read found SMTP, QRZ, or HamQTH values, they appear as editable defaults.

### Administrator

The package starts with the administrator `admin`. You may rename the account. Enter the new username and a new password of at least 8 characters. The start password is not asked. The password must not stay `admin`. After installation this local password signs the administrator in, in both local and Wavelog mode.

Use the steps at the top to go back and correct an earlier page. Values already entered stay filled in.

If users were taken over from Wavelog, the list is shown again. Those Wavelog passwords were not copied. In local mode each account gets a random password nobody knows; after installation set a start password for each user under **Users** with **Reset password**. In Wavelog mode the ticked Wavelog administrators become QSL-Mail administrators when they sign in with their Wavelog credentials. The start administrator password must still be changed.

### Write configuration

Review the summary and write the configuration. The installer writes `config.toml`, creates the data directory and `data/secret.key`, stores the changed administrator, writes `data/install.lock`, and locks itself.

Open the application and sign in. The administrator uses the name from the installer and the new password, in local mode and in Wavelog mode. Other users in Wavelog mode use their Wavelog username and Wavelog password. The API token can be entered under Account after sign-in.

## 4. After installation

While `config.toml` exists, `/install/` stays locked and returns “already installed”.

Keep these files on the server. An update must not overwrite:

- `config.toml`
- `data/`
- `data/secret.key`

If `data/secret.key` is lost or replaced, every account must enter its Wavelog token again. Back up `data/` and `data/secret.key` together with the database. `config.toml` is not part of the backup archive.

A later update with an existing `config.toml` does not open the installer and leaves the stored data in place.

## 5. Scheduled jobs

Schedule `php bin/adressen.php` about every 15 minutes, `php bin/posteingang.php` if mail reception is on, and `php bin/hinweise.php` once a day. Run them as the same user as the website. After installation the installer shows a copy-paste template with the paths of this installation. Replace `/path/to/qsl-mail` with that folder if you set the jobs up by hand.

Look up missing e-mail addresses about every 15 minutes:

```bash
*/15 * * * * php /path/to/qsl-mail/bin/adressen.php
```

If mail reception is on, collect replies about every 10 minutes:

```bash
*/10 * * * * php /path/to/qsl-mail/bin/posteingang.php
```

Send the daily QSL notices once a day:

```bash
15 7 * * * php /path/to/qsl-mail/bin/hinweise.php
```

The same commands can be started by hand. A second run does not start while the first still holds its lock.

`bin/benutzer.php` is not a scheduled job. The [README](../README.md#own-users-mode--local) documents it for local users: `php bin/benutzer.php admin-anlegen <name>` creates an administrator, `php bin/benutzer.php passwort-setzen <name>` sets a new password, and `php bin/benutzer.php liste` lists users. The guided installer already creates the start administrator and requires the password change.
