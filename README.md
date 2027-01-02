# QSL-Mail

**English** | [Deutsch](README.de.md)

A companion app in PHP that designs QSL cards for QSOs from Wavelog and sends them by email. The recipient can confirm receipt and upload their own card. Optionally this also works as a reply to the email. Other radio amateurs can request a card themselves on the public page `/request`.

Wavelog is accessed only through **API v2**. Stations, logbooks and the Wavelog configuration are never written. After a successful send, the app sets only `qsl_sent=R` for PSE QSL, otherwise `qsl_sent=Y`, `qsl_sent_via=E` and `qslsdate` to today's date. With TNX QSL the QSO then counts as finally confirmed, locally and in Wavelog with `qsl_rcvd=Y`, `qsl_rcvd_via=E` and `qslrdate`. Confirming a PSE send sets the same received fields. The status can be changed by hand in the [callsign window](#callsign-window). Uploaded return cards stay in this app because Wavelog has no API for them.

**Wavelog 3.2.6 or newer** is required. The minimum PHP version is that of Wavelog, currently PHP 8.2 according to its installer. If the local Wavelog installation requires a higher version, that one applies. The installer requires the extensions `curl`, `gd`, `pdo_sqlite`, `mbstring`, `fileinfo`, `openssl` and `zip`. Stored Wavelog tokens are encrypted with `sodium` or, as a fallback, `openssl`. `mysqli` is optional and needed for the installer to read mail settings and users from a local Wavelog database.

The 0.8 beta package includes `tests/` and `docs/`.

## Setup

A step-by-step guide is in [`docs/installation-en.md`](docs/installation-en.md).

New installations open the installer in the browser (`/install/`). It starts in English; German can be selected. It checks the requirements, reads values from Wavelog on the same server without changing them, writes `config.toml` and then locks itself. An existing `config.toml` is kept on updates.

- If Wavelog is on the same server, the API token may stay empty in the installer. Otherwise it is required. Other users enter their token after signing in.
- A separate step asks whether to take over users from Wavelog or create local users. Taking over needs Wavelog on the same server and a readable database. Wavelog administrators (`user_type` 99) appear in red; a checkbox decides whether they become administrators in QSL-Mail.
- Imported users are created as local accounts with a random password. Wavelog passwords are not copied. In `local` mode an administrator sets a start password for them under **Users**. In `wavelog` mode they sign in with their Wavelog credentials, and the admin role chosen in the installer applies there too. It is tied to the Wavelog user ID (`settings`, key `wavelog_admin_ids`) and is dropped when the account is deleted. The owner of `wavelog_token` remains administrator in any case. Existing installations get no rights retroactively.
- The sign-in mode `local` or `wavelog` is a separate choice.
- The initial administrator `admin` may be renamed and gets a new password of at least 8 characters that must not be `admin`. The initial password is not asked for.
- The steps let you go back and correct an earlier page; entered values are kept.

After installation, schedule `php bin/adressen.php` about every 15 minutes, `php bin/posteingang.php` about every 10 minutes if mail reception is on, and `php bin/hinweise.php` once a day. Run them as the same user the website runs as. The installer shows a copy-and-paste template with the paths of this installation.

### Manual setup

Without the installer, copy the template and fill it in:

```bash
cp config.example.toml config.toml
```

`config.toml` stays in the repository root, is not copied to `public/` and must not be committed. Alternatively set the same values as environment variables:

| Purpose | TOML | Environment |
| --- | --- | --- |
| Wavelog base URL | `wavelog_url` | `WAVELOG_URL` |
| API v2 token | `wavelog_token` | `WAVELOG_TOKEN` |
| Public HTTPS address for confirmation links | `public_base_url` | `PUBLIC_BASE_URL` |
| Language of the operator pages (`de` or `en`, default `de`) | `language` | `QSLMAIL_LANGUAGE` |
| QRZ user and password | `[qrz]` | `QRZ_USERNAME`, `QRZ_PASSWORD` |
| HamQTH user and password | `[hamqth]` | `HAMQTH_USERNAME`, `HAMQTH_PASSWORD` |
| SMTP | `[smtp]` | `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_FROM`, `SMTP_STARTTLS`, `SMTP_SSL` |
| Return cards by email reply (optional) | `[inbox]` | `INBOX_ENABLED`, `INBOX_REPLY_ADDR`, `INBOX_IMAP_HOST`, `INBOX_IMAP_USERNAME`, `INBOX_IMAP_PASSWORD` etc. |
| Sign-in (`off`, `local`, `wavelog`; default `off`) | `[auth]` `mode` | `QSLMAIL_AUTH_MODE` |
| Minimum length of new passwords (6 to 128, default 8) | `[auth]` `min_password_length` | `QSLMAIL_MIN_PASSWORD_LENGTH` |
| Sign-out after inactivity in minutes (1 to 1440, default 10) | `[auth]` `idle_timeout_minutes` | `QSLMAIL_IDLE_TIMEOUT_MINUTES` |
| Data directory (default `data/`) | `data_dir` | `QSLMAIL_DATA` |
| Key for stored Wavelog tokens (optional) | `[auth]` `secret_key` | `QSLMAIL_SECRET_KEY` |

QRZ and HamQTH credentials and SMTP then live in the configuration of **this app**. On the same server the installer may read them from Wavelog and show them as editable defaults. During operation they are not read from Wavelog again. QRZ, HamQTH and SMTP may stay empty.

`public_base_url` is the public HTTPS address where the app is actually reachable, including any subdirectory and without a trailing slash. If the app sits next to Wavelog at `https://example.org/qsl-mail/public/`, use `https://example.org/qsl-mail/public`. Confirmation links, password reset links, links in notifications and the `/request` address shown under **QSL requests** are built from it. If the value is not a public HTTPS address, qsl-mail uses `https://do4xy.de/qsl-mail`.

## Installation next to Wavelog

The app runs on Apache2 under Plesk and can sit alongside Wavelog. The document root does not have to point to `public/`. The app detects whether it is reached through the repository root, through `public/` or through a subdirectory such as `/qsl-mail/public`.

1. Put the repository in a folder next to or below the Wavelog installation, for example `qsl-mail/`.
2. Make `data/`, and for the installer also the repository root, writable for the Plesk PHP user.
3. Serve the domain over HTTPS.
4. Open the installer or create `config.toml` by hand, and set `public_base_url` to the address of the chosen start page.
5. Apache must evaluate `.htaccess` (`AllowOverride`). The rules block `config.toml`, `bin/`, `src/`, `data/`, `templates/`, `tests/` and `assets/`, even if the document root is above `public/`. Existing files in `public/` are served directly; all other app paths go to `index.php`.

Start page, with and without `index.php`:

| Location | Start page |
| --- | --- |
| Document root is `public/` | `https://…/` or `https://…/index.php` |
| Document root is the repository | `https://…/` or `https://…/index.php`, also `https://…/public/` |
| App is under `/qsl-mail` | `https://…/qsl-mail/` or `https://…/qsl-mail/index.php`, also `https://…/qsl-mail/public/` and `https://…/qsl-mail/public/index.php` |

Then sign in, store your own token under **Account**, choose a station, check the QSOs, choose and confirm a card design for the send run, and send the cards. The interface takes over the theme of the Wavelog installation. qsl-mail does not import a card image from Wavelog because Wavelog API v2 does not provide one; upload your own artwork under **Card design**.

## Language and cookies

The operator pages are available in German and English. The language choice is in the menu at the top right below the menu items, so below **Account** when signed in. On the sign-in page, in the preview, on the cookie page and on access denied it is at the top of the page. The order of precedence is `?lang=`, the `qslmail_lang` cookie, the browser language and finally `language` from the configuration.

The language cookie is set only with consent. The choice can be changed via **Cookies** in the footer. The public pages `/bestaetigen` and `/request` have their own choice of 11 languages.

## Overview and sending

The **Overview** shows the QSOs of the selected station profile.

- **Filters:** "Hide paper QSLs marked as sent" (off by default), "Hide electronically confirmed QSOs" for LoTW, eQSL, Club Log and QRZ (on by default) and a search for part of a callsign. Filters and rows per page are remembered.
- **PSE QSL and TNX QSL:** At most one of the two boxes is ticked; both may be empty. Without a choice of your own, TNX QSL applies if the QSO counts as received in Wavelog, otherwise PSE QSL. In the overview one clears the other. If both still arrive or both were stored earlier, TNX QSL applies. Ticks and comment are saved when changed.
- **Template:** TNX QSL uses the TNX template. PSE QSL and sends without a tick use the PSE template with a confirmation link. The overview shows which templates are used.
- **Design:** Choose and confirm exactly one design before each run, see [Card designs](#card-designs).

### Callsign window

Clicking the callsign on the overview, **Received cards** and **QSL requests** opens the available QSO data, the owner's details, the status with dates and the email address.

After an extra confirmation the window changes the status locally and in Wavelog:

- **Mark confirmed** confirms the QSO.
- **Reopen confirmation** withdraws the confirmation (`qsl_rcvd=N`).
- **Reset upload** unlinks the return card and also reopens the confirmation.
- **Reset send** discards the send, invalidates its confirmation link and sets `qsl_sent` and `qsl_rcvd` in Wavelog to `N`.

An address entered or corrected here takes precedence over the address in the QSO and can apply to other QSOs with the same callsign. Afterwards the callsign can be locked against QRZ, HamQTH and later sources. The lock appears as a red closed padlock; clicking it unlocks the address.

## Confirmation page

Through the link in the PSE QSL email (`/bestaetigen/<token>`) the other station sees the card that was sent and confirms receipt. Optionally they upload their own card as PNG, JPEG or WebP up to 8 MB. A TNX QSL email has no such link; sending it closes the QSO.

- The file picker (**Choose file**, **No file selected**) is translated into all 11 languages of the page.
- The image can also be dragged and dropped into the field. Format and size are checked immediately.
- Anyone confirming without an image for the first time is asked whether to upload a photo instead. **Confirm without a card** finishes anyway.

### Flow from QSO to return card

```mermaid
flowchart TD
    Q(["QSO in Wavelog"])

    Q --> O["Overview loads QSOs and filters them"]
    O --> A["Email address from QSO, QRZ or HamQTH"]
    A --> M["Manual send with PSE or TNX"]
    M --> S["PSE: card by email with confirmation link"]
    M --> TNX["TNX: card by email, QSO closed, no upload"]
    S --> W1["Wavelog: qsl_sent = R for PSE, else Y"]
    TNX --> W1T["Wavelog: qsl_sent = Y and qsl_rcvd = Y"]
    W1T --> E

    W1 --> C["/bestaetigen"]
    W1 --> E["Reply by email, if inbox is on"]
    C -->|"with card"| U
    C -->|"without card, after the question"| W2
    E -->|"matched and valid card"| U
    E -->|"unclear or no valid card"| P["Review folder"]

    Q --> R["/request matches the QSO"]
    R -->|"no match"| N["Same message either way"]
    R -->|"match"| F{"Automatic mode on and no send yet?"}
    F -->|"yes"| D{"Card uploaded?"}
    F -->|"no, or send failed"| G["Approval under /anfragen"]
    G -->|"approved"| D
    G -->|"rejected"| X["Uploaded card is deleted"]
    D -->|"no, PSE"| S
    D -->|"no, TNX"| TNX
    D -->|"yes"| T["Thank-you mail with TNX QSL, qsl_sent = Y, QSO closed"]
    T --> U

    U[("Card stored in data/uploads/ and linked to the send")]
    U --> W2["Wavelog: qsl_rcvd = Y, qsl_rcvd_via = E, date"]
    U --> V["Shown under /erhaltene-karten and in the overview"]
```

After a confirmation without a card, a return card can be added later. All return cards are under **Received cards** and can be downloaded there individually or together. If the update in Wavelog fails, the card stays stored: for email replies the next run tries again; for `/request` with a card there is no automatic retry.

## Card designs

- **Card design** shows all designs the account can use: own designs, the standard cards from `assets/karten/` and the station card of the selected station (callsign, QTH, country and locator from your own Wavelog station profile; it is created once your token is stored under **Account** and regenerated when the profile changes in Wavelog).
- **Own designs:** Each account can upload, rename and remove any number of them. Only that account sees them, not even administrators.
- **Standard cards in `assets/karten/`:** Bundled cards and cards provided by an administrator live in this repository folder. Putting a suitable image file there is enough. Only administrators add, rename or remove such cards; all users can choose them. A card can be removed only while no running send uses it. Regular users choose the card and save only their own layout. For all five bundled cards the default layout with logo from `assets/karten/kartenlayouts.json` applies until a user or an administrator saves a layout of their own. If the server cannot write to the folder, new uploads stay in `data/designs/blanko/`; the app still reads the files in `assets/karten/`. On startup qsl-mail takes over earlier blank cards from `data/designs/blanko/` into `assets/karten/` if the folder is writable. The old files stay in place.
- **Transferring admin layouts:** `php bin/kartenlayouts.php export <directory>` writes the shared layouts and logos of the standard cards, matched by file name. `php bin/kartenlayouts.php import <directory>` reads them on an installation that has been started at least once. User copies, accounts and tokens are not included. For the repository, copy `kartenlayouts.json` and the `logos/` folder from the export to `assets/karten/`. The app then loads layout and logo as the default without an import. Saved layouts keep precedence and their own logo. Users' personal copies take over the logo of the standard card. Older copies without a logo get it once; if a user removes it afterwards, it stays removed.
- **Format:** DIN A6, 148 × 105 mm landscape (105 × 148 mm portrait works too). Uploads and files in `assets/karten/` (PNG, JPEG, WebP) must have roughly this aspect ratio (±12 %) and are scaled to 874 × 620 pixels (150 dpi). The orientation follows the image. Fields are printed according to the layout, or with the previous fixed lettering if there is none. Printed field boxes do not create an automatic layout.
- **Sending:** Before each manual send run, choose and confirm exactly one design on the overview. Without choice and confirmation nothing is sent. The choice applies to all cards of the run and appears in the **Log** ("Design: … · Versandlauf …"). The station's default is preselected, otherwise the design last used for the station; the confirmation must still be ticked. The **Preview** shows the chosen design.
- **Modified standard cards:** When a user without admin rights saves their own layout for a standard card, a copy is created for the selected station (key `d:<id>@<station>` in `card_layouts`; `station:<id>` for the station card, there also for administrators). It appears on the card design page under **Own designs**, is marked as a modified standard card and names the station. **Delete copy** removes only this layout and its logo; the unmodified standard card then applies to the station again. Older copies saved for the whole account still apply to all stations and are split per station on the first change or deletion.
- **Default card:** **Set as default** chooses one card per account and station that is always preselected for sending. **Clear default** undoes the choice. Without a default the last used design applies. If the chosen card or copy is deleted, that earlier behaviour applies again and a notice appears on the overview and card design pages. The choice is stored in `settings` under `default_design_station_<id>`. Automatic sending for QSL requests reads it via `Store::defaultDesign($stationId)`.
- **File names of sent cards:** Each card gets its own name in the pattern `qsl-DO4XY-DL1ABC-2026-12-29-3f9a1c0b7d2e4a61.png` (own station, other station, send date in UTC, random identifier). The same name is used for the file in `data/cards/`, the email attachment and the account export. Cards stored earlier keep their file name on the server and appear in the export under a stable name in the same pattern, without the own station.
- **Confirmation links** show the card as it was sent. Later renaming or removing designs does not change that.
- **Card designer:** **Edit layout** on the card design page. Drag or tap fields (callsign, Date (UTC), Time (UTC), band, frequency, mode, RST sent and received, name, QTH, locator, own callsign, station data, PSE QSL, TNX QSL and comment) and free text onto the card. PSE QSL and TNX QSL print only a cross when the box is ticked on the overview. Set font, size, colour, bold, alignment and width, check with a real QSO of the station and save. Administrators can choose **Sample data** with PSE QSL or TNX QSL instead. New fields start in Mono at 9 pt. A logo (PNG, JPEG or WebP, at most 2 MB and 2000 pixels per side) can also be added, moved and resized in width. Unsaved changes are saved before a logo upload and before switching QSO or language.
- **Scope of a layout:** The layout applies to this design. For a shared standard card an administrator saves the layout for everyone without their own; other users save their own copy per station. The card file stays unchanged. **Restore previous lettering** deletes the saved layout. The next available layout then applies: the administrator's, then the bundled default layout, otherwise the previous fixed lettering.

### Migration to multiple designs

Runs automatically and only once on the first request after the update (flag `design_library_migrated_at`):

1. Each earlier station design `data/designs/<account>/<station>.png` becomes an own design of that account named "Bisheriges Design Stationsprofil <station>" and is preselected for that station.
2. If a default file still exists at `default_design` and it is not the withdrawn file `assets/do4xy-qsl-card.png`, the earlier account (account 1) gets this card as an own design "Bisherige Vorgabe-Karte", preselected for stations without their own design. If the file is missing, the migration continues. The withdrawn card is not taken over.
3. Generated standard cards are not migrated; they remain available as "Standard card <callsign>".
4. The old files stay in place. New own designs are in `data/designs/<account>/eigene/`. Standard cards, including those provided by the administrator, are in `assets/karten/`. Going back to the old version needs no further steps; it ignores the new tables `card_designs` and `send_runs` and the new columns in `sends`. It does not know designs uploaded after the update.

## Email templates

Under **Email templates** (`/vorlagen`) the administrator defines the defaults for PSE QSL and TNX QSL. Other accounts see the defaults, cannot change them and save their own texts for their own account only. Sending uses the ticked own template of that kind (`is_default`). If none is ticked, the admin default applies. A copy of a default is ticked automatically. On update, the own template used so far is ticked once if it was not. The same page holds the thank-you text for QSL requests with an upload.

- The HTML editor formats the text. Placeholders such as `{{callsign}}`, `{{band}}`, `{{freq}}` and `{{confirm_link}}` are replaced when sending. Older German placeholders remain valid.
- The card is always attached as PNG. `{{qsl_card}}` also embeds it, and `{{logo}}` inserts the QSL-Mail logo.
- **Export and import:** `php bin/mailtexte.php export <directory>` writes the admin defaults and the thank-you text to `mailtexte.json`. `php bin/mailtexte.php import <directory>` reads them on an installation that has been started at least once. The administrator exports and imports the same file on the **Email templates** page. The bundled default is in `assets/mailtexte.json`. Accounts' own templates, accounts and tokens are not included.

## Sign-in

Without a setting (`[auth] mode = "off"`) the operator pages are reachable without signing in, as before. With `mode = "local"` or `mode = "wavelog"` all pages are protected except the public ones: the sign-in page, password reset pages, registration when enabled, the request page `/request`, the cookie page `/cookies`, the confirmation page with token, the card image, the uploaded card, the logos (`/app-logo` for QSL-Mail in the header, `/logo` for AppStrakt in the footer), the favicon (`/favicon.ico`), the stylesheet, the scripts for the editor and callsign window, the landing page teaser image, flags and fonts. The preview of the confirmation page belongs to the operator area.

Both modes:

- A session lasts at most 12 hours. Without a page or form request it ends after `idle_timeout_minutes` (default 10). With "Stay signed in" on the sign-in page the session lasts 30 days from sign-in, even after a browser restart and without an idle timeout. Signing out, a password change, and disabling or deleting the account end it earlier; after changing your own password a new, ordinary session continues in the same browser. qsl-mail notices changes made directly in Wavelog, such as a new Wavelog password, only at the next sign-in. After 5 failed attempts for one name (or 50 in total) within 15 minutes, sign-in is blocked temporarily.
- The sign-in log under **Users** stores event, name, reason and time, but no IP addresses, passwords or tokens.
- The session cookie is `Secure`. Locally with the PHP built-in server, sign-in therefore works only via `http://localhost`.
- When switching to `local`, existing Wavelog sessions are no longer valid. In `wavelog` mode the local administrator's session stays valid.

### Own users (`mode = "local"`)

The installer creates the first administrator. For a manual setup, create it on the server via SSH before enabling this mode. The password is asked for without echo:

```bash
cd /path/to/qsl-mail
php bin/benutzer.php admin-anlegen <name>
```

Run the command as the same system user that runs PHP for the domain (under Plesk the subscription's system user) so that `data/qslmail.db` stays writable for the website. Then set `mode = "local"` under `[auth]` in `config.toml`.

- An administrator creates further users under **Users**. Roles: **Administrator** (everything, including user management, standard cards, email template defaults, email reception, notification texts, backup and the system settings under **QSL requests**) and **Operator** (the remaining pages). Users can also be disabled, have their password reset and be deleted there.
- Public registration is off by default. An administrator can enable it under **Users**. The sign-in page then shows **Register**. In `local` mode this creates an operator account; in `wavelog` mode it leads to account creation in Wavelog. When disabled, the button is missing and `/registrieren` redirects to sign-in.
- New users and users whose password was reset must set their own password at the next sign-in.
- Each account enters an email address under **Account**. The sign-in page shows **Forgot password**. The link goes to the stored address and is valid for one hour. Without an address the response stays the same. In `wavelog` mode this applies only to local accounts such as the local administrator; Wavelog passwords are managed in Wavelog.
- **Notifications** about received or requested QSL cards are chosen by each account under **Account**: no email (default), immediately or once a day. `php bin/hinweise.php` sends the daily email; the result is in `data/hinweise.log`:

  ```bash
  15 7 * * * php /path/to/qsl-mail/bin/hinweise.php
  ```

- An administrator designs the texts of these emails under **Notification** in the menu (`/benachrichtigung`, formerly `/hinweistexte`) in the HTML editor, in German and English. `%s` stands for the callsigns and, in the footer, for the link to the received cards. Variables from the email templates such as `{{freq}}` and `{{logo}}` are allowed; QSO details are filled only for exactly one callsign, and `{{confirm_link}}` and `{{qsl_card}}` stay empty, as does `{{logo}}` in the subject. Without changes the previous texts apply.
- Change your own password: **Account** in the menu. New passwords need at least `min_password_length` characters (default 8).
- Each user stores their own Wavelog API token under **Account** (see [Separate accounts](#separate-accounts)). The first administrator takes over earlier data and, without an own token, keeps working with `wavelog_token` from `config.toml`.
- Locked out: `php bin/benutzer.php passwort-setzen <name>` sets a new password and ends all sessions of that user. `php bin/benutzer.php liste` shows all users.

### Wavelog accounts (`mode = "wavelog"`)

In `wavelog` mode the local administrator signs in with the name and password set by the installer. Every other user of the Wavelog instance at `wavelog_url` signs in with their **Wavelog username and Wavelog password**. qsl-mail checks these against the Wavelog login and does not store the Wavelog password. A wrong password shows a hint that the password may have been changed in Wavelog. The local administrator does not see this hint. No MySQL access is needed; just set `mode = "wavelog"` under `[auth]` in `config.toml`.

- **After signing in:** Enter the personal API v2 token (`wl2_…`, scopes see [Wavelog token](#wavelog-token)) under **Account**. It is not required for signing in. qsl-mail checks it via `GET /api/v2/token` and stores it encrypted for this account.
- **Revoked token:** If Wavelog rejects the stored token, qsl-mail fetches nothing more for this account and asks for a new token under **Account**.
- Roles: The local administrator remains administrator. The Wavelog account that owns the `wavelog_token` configured in qsl-mail is also **Administrator**; all other Wavelog accounts are **Operators**, except those the installer took over as administrators. If the owner cannot be determined, for example without a token, a known account keeps its previous role. The first of the installer account and the token owner to sign in takes over earlier data if nobody owns it yet.
- If Wavelog is unreachable at sign-in, qsl-mail rejects it with the same message as for wrong credentials. Running sessions stay valid until they expire.
- In this mode **Users** shows who has signed in. Creating, roles and password reset for Wavelog accounts are not available here; these accounts are managed in Wavelog. The local administrator changes their password under **Account**.

## Separate accounts

With sign-in (`local` or `wavelog`) each user has their own account. It sees and edits only its own QSOs, sent cards, received return cards, QSL requests, card designs, own email templates, card fields, filters and page settings, the log and the related figures. This also applies to administrators; in addition they manage users, the standard cards for everyone (see [Card designs](#card-designs)), the defaults of the [email templates](#email-templates), [email reception](#return-cards-by-email-reply), the notification texts, the [backup](#backup-and-restore) and the system settings of [QSL requests](#qsl-requests-via-request).

- **Own QTH:** The QTH from the respective Wavelog station profile takes precedence. Under **Account** you can enter an own QTH of up to 80 characters for each station ID. It applies only to that station and only if Wavelog has no QTH or **Replace QTH from Wavelog** is ticked. It is used on the station card, in the footer of cards without their own layout, in the designer field "Own QTH", in the placeholder `{{station_city}}` and in the station selection. Free text in the designer, a place that is part of the card image and cards already sent stay unchanged. An empty field restores the QTH from Wavelog. Nothing is changed in Wavelog.
- **Own Wavelog token:** Store and replace it under **Account** and test it with **Check connection**. qsl-mail checks the token with Wavelog before saving (in `wavelog` mode it must belong to the signed-in Wavelog account). QSO retrieval, station profiles and Wavelog updates of the account use only this token. Without a token qsl-mail shows the account no QSOs.
- **Administrator without QSO transfer:** If the token is missing, the overview points administrators to the token and to disabling sync. Under **Account**, **Disable sync** turns sync off for this administrator account; **Enable sync** turns it back on. With sync disabled the overview shows the QSL-Mail logo, the text "Sync disabled" and statistics from local data: users, QSLs sent, QSLs received, requests and top user, each for day, month, year and all time. Regular users keep the previous notice and still need their token.
- The token is never shown again, only its last four characters. It is stored encrypted in `data/qslmail.db` (libsodium secretbox, otherwise AES-256-GCM) and is not logged.
- **Key:** `[auth] secret_key` or `QSLMAIL_SECRET_KEY`; otherwise qsl-mail creates `data/secret.key` on first save (readable only by the PHP user). Back up the file together with the database. If the key is lost or changes, all accounts must store their token again; nothing else is lost.
- **Confirmation links** for other stations keep working without sign-in. qsl-mail finds the card through the link, assigns it to the account that sent it and confirms in Wavelog with that account's token.
- **Earlier data:** Everything from operation without accounts belongs to the first account, whichever signs in first: the first local user created or, in `wavelog` mode, the owner of `wavelog_token`. Without an own token this account keeps working with `wavelog_token` from `config.toml`.
- **Mode `off`** works unchanged with `wavelog_token` from `config.toml` and the earlier data.
- **Export:** **Export cards** under **Account** downloads a ZIP file with this account's sent cards (`karten/`), received replies (`antworten/`) and images from open QSL requests (`anfragen/`). This needs the PHP extension `zip`.
- **Deletion:** When a local user is deleted under **Users** or someone deletes their own account under **Account**, qsl-mail permanently removes all data and files of that account: sent and received cards, own designs, layouts, logos, templates, QSL requests, log, settings and the stored token. Sessions end and the account's confirmation links stop working. Shared standard cards, sign-in log entries, emails in the reply mailbox and the data in Wavelog are kept. The last active local administrator cannot be deleted.

### Migrating an existing installation

The migration runs automatically and only once on the first request after the update:

1. qsl-mail writes a backup copy `data/qslmail.vor-benutzertrennung-<date>-<time>.db`.
2. All existing sends, log entries, templates, card fields, callbook results, names and settings are assigned to the account "Bisheriger Betrieb". The Wavelog theme cache stays shared.
3. Card designs move from `data/designs/<station>.png` to `data/designs/1/<station>.png`.
4. At the next sign-in the first local administrator (in `wavelog` mode also the owner of `wavelog_token`, if nobody owns the data yet) takes over this account. All other users get an empty account and store their own token under **Account**.

Back up `data/` before updating. To return to the old version, put the backup copy back as `data/qslmail.db` and move the designs from `data/designs/1/` back to `data/designs/`.

## Optional: PHP built-in server

The PHP built-in server is only an optional hint for local trials. It is not the way to operate under Plesk.

```bash
php -S 127.0.0.1:8080 -t public public/router.php
```

## Wavelog token

Create an API v2 token (`wl2_…`) with these scopes:

- `qso:read`
- `qso:write`
- `station:read`
- `lookup:read`
- `confirmation:read`

`lookup:read` is used for name lookup through Wavelog, `confirmation:read` for faster detection of electronic confirmations.

Every personal token an account stores under **Account** needs the same scopes. Without `station:read`, `qso:read` or `qso:write`, **Account** does not save the token and names the missing permission; if only `lookup:read` or `confirmation:read` is missing, it is saved and the limitation is explained.

qsl-mail sends every token as `Authorization: Bearer …` and additionally as `X-API-Key`, because Apache under Plesk often does not pass the `Authorization` header to PHP. If `wavelog_url` redirects (for example from `http://` to `https://`), qsl-mail follows with the token only on the same host; otherwise set `wavelog_url` to the final address. If Wavelog rejects a token, the reason appears on **Account** and in the sign-in log under **Users**, never the token itself.

## Flags

The overview, **Received cards**, **Log** and **Preview** show the flag of the country of origin after the callsign. The country comes from the Wavelog QSO data (DXCC or country name). The JSON list of API v2 does not currently include these fields, so qsl-mail reads them from the ADIF export of the same QSO list. If the country is missing or there is no flag, the spot stays empty.

The flags are stored locally in `public/static/flags/`. Nothing is fetched from a third-party service. The SVG files come from [flag-icons](https://github.com/lipis/flag-icons) and are under the MIT licence, see `public/static/flags/LICENSE.txt`.

## Background run for addresses

A locked or manually entered address comes first, then the QSO field `email`, then the stored result. If the address is missing, `php bin/adressen.php` fetches it from QRZ and then HamQTH and stores it per account. During the lookup the overview shows "Looking up address"; without a match or without a configured callbook it shows "no email". Without an address the QSO cannot be selected for sending.

Schedule `php bin/adressen.php` about every 15 minutes as a scheduled task in Plesk or in the crontab. Run it as the same user the website runs as. For example:

```bash
*/15 * * * * php /path/to/qsl-mail/bin/adressen.php
```

The same command works by hand. A second run does not start while the first holds the lock `data/adressen.lock`. The time budget is 60 seconds, adjustable with `--budget=90`. The result is in `data/adressen.log`, without tokens or passwords.

## Return cards by email reply

The feature is off by default. While it is off or incompletely configured, sending is unchanged. The PHP extension `imap` is not needed, but `openssl` is for TLS.

Administrators switch reception on and off on the **E-mail receipt** page (`/posteingang`). `[inbox] enabled` is only the initial value; after first use the switch applies, also for `bin/posteingang.php`. The same page shows mailbox usage: the quota if the server reports one, and always the number and size of emails in the three folders. In sign-in mode `off` the menu item appears only once `imap_host` is set.

1. Create a dedicated mailbox for replies, for example `qsl-reply@example.org`, and allow IMAP access. Sign-in with username and password is supported, OAuth is not.
2. Fill in the `[inbox]` section in `config.toml` (all keys are in `config.example.toml`) and set `enabled = true`. Every key also works as an environment variable `INBOX_<KEY>`. qsl-mail creates missing target folders itself. If the server requires folders below `INBOX`, this automatically becomes something like `INBOX.QSL-Verarbeitet`, and a `/` in the name is replaced by the server's separator. Existing folders are reused. If the server refuses to create a folder, the error message names the folder and the server's response.
3. Set `plus_addressing = true` only if the mail server delivers `name+id@example.org`. Otherwise replies are lost.
4. When mail reception is on, start `php bin/posteingang.php` once by hand and then set it up as a scheduled task. Run it as the same user the website runs as:

```bash
*/10 * * * * php /path/to/qsl-mail/bin/posteingang.php
```

From then on every QSL email sent carries a random `Message-ID` and `Reply-To`, including TNX QSL. The thank-you email for QSL requests with an upload is excluded. qsl-mail does not append a note about replying; add one to the template if you want it.

`folder` is read (default `INBOX`). Afterwards emails move to `processed_folder` (default `QSL-Verarbeitet`) or `review_folder` (default `QSL-Pruefen`).

- **Matching:** Plus address and `In-Reply-To`, then `References`, then a quoted confirmation link. The link also identifies replies to older emails if they arrive in this mailbox. The sender address does not matter.
- **Acceptance:** The image is stored like an upload and the QSO is confirmed in Wavelog. If that fails, every further run tries again. With several images the one with the most pixels counts. Ignored are your own card (also scaled down or recompressed), images below 300 × 200 pixels, signatures, business cards and appointments. Automatic replies, bounces and an identical image sent again move to `processed_folder` without changes.
- **Review:** Unclear or missing matches, emails without a card, rejected formats, oversized files and emails with a different image for an existing return card go to `review_folder`. If the account is known, there is a log entry "E-mail for review".
- **Limits:** `max_message_mb` (default 25), `max_per_run` (default 50), images up to 8 MB and 40 megapixels. With `since = "YYYY-MM-DD"` older emails are left untouched, which is useful in a mailbox already in use.
- **Encryption:** TLS is mandatory for remote servers. `imap_security = "ssl"` encrypts from connection setup (IMAPS, usual port 993) and is recommended. `"starttls"` starts unencrypted and switches to TLS before sign-in (usual port 143); if the server does not offer it, qsl-mail aborts. If `imap_port` is in the file, the value must match. Certificate and server name are always checked and this cannot be disabled. `imap_host` must be the name in the certificate.
- **Retention:** `processed_retention_days` (default 90) permanently deletes processed emails after that many days. `review_retention_days` (default 0) applies separately to the review folder. `0` means never, as does an invalid value. The period starts when the run records the email in the target folder. Unprocessed emails in the inbox folder are never deleted. Deletion happens only with reception on and only with `UIDPLUS`; each deletion round is in `data/posteingang.log`.
- **Duplicate replies:** A byte-identical email is only moved to the same folder. A new email with the same image is ignored; one with a different image goes to the review folder. The existing card is kept in every case.
- **Operation:** Emails are never answered. The server must support `MOVE` or `UIDPLUS`. The database remembers emails already processed. The lock is in `data/posteingang.lock`, the result without credentials or email content in `data/posteingang.log`. When an account is deleted, its entries disappear from the database; the emails in the mailbox remain.

## QSL requests via /request

At `/request` other radio amateurs can request a QSL card without signing in. The page is available in the same 11 languages as the confirmation page.

1. The requester enters both callsigns, date and time in UTC, frequency (MHz, kHz or band), mode, RST and their email address. All fields are required.
2. Compared are the callsigns, the time within the tolerance, the band and the mode group (phone, CW, digital). If band or mode is missing in the log, that comparison is skipped. The RST value is not compared because direction and notation often differ.
3. On a match the requester can request the card and optionally upload their own image. The same rules as on the confirmation page apply.

- **Automatic sending:** The station's default goes straight to the given address. Without a default the last used design applies, otherwise the station card. An uploaded return card is linked to the QSO and confirmed in Wavelog. The email address is not verified before sending. Each account can turn automatic sending off under **QSL requests** (`/anfragen`).
- **Approval:** Without automatic sending, after a failed send and when qsl-mail has already sent a card for the QSO, the request waits. The overview reports open requests. **QSL requests** shows log data, entries and the uploaded image. **Approve and send** sends the chosen design; **Reject** discards the request with its image. Only one request per QSO is possible.
- **System settings:** On the same page administrators switch the feature on or off for everyone and set the time tolerance from 0 to 120 minutes (default 15).
- **Landing page teaser:** Below the content of the sign-in, confirmation and request pages a teaser invites visitors to the landing page. German pages open the configured address (default `https://do4xy.de/qsl-mail-landingpage/`), all others `en.html` next to it, provided the address points to a directory or `index.html`. Under **QSL requests** administrators turn the teaser off for all three pages together and change the target URL. It is on by default.
- **Requests with an upload:** Automatic sending and approval set TNX QSL, clear PSE QSL and use the thank-you text. Without an own thank-you text the administrator's default applies. It also replaces own templates and contains no confirmation link. If the usual template embeds the card with `{{qsl_card}}`, the thank-you email does too. The text can be edited on the **Email templates** page. Requests without an upload follow the QSO's tick and use the matching PSE or TNX template of the account or the admin default.
- **Finding users:** The search covers the station profiles of active users with this callsign. If only the account's callsign matches, all its stations are searched. qsl-mail remembers station callsigns when the overview is opened and refreshes them on requests at most once a day.
- **Protection:** Checking starts only when all fields are filled. Unknown users and missing QSOs give the same message. A match is valid for 30 minutes. Limits for checks: 10 per hour and IP (IPv6 per /64), 10 per day and callsign pair, 60 per hour and station, 500 per hour in total. Submissions: 5 per day and email address, 50 per day and account. The IP comes from `REMOTE_ADDR`; behind a reverse proxy the web server must put the real address there.
- Both switches are on initially. Switches and tolerance are in `settings` (`requests_enabled`, `request_tolerance`, `request_auto`).

## Backup and restore

Administrators find the **Backup** page (`/sicherung`) in the menu. In sign-in mode `off` everyone counts as administrator, so the page is reachable without signing in.

**Download backup** creates an uncompressed ZIP archive with the data of all accounts:

- `data/qslmail.db`, a consistent copy of the database with send history, log, QSL requests, templates, layouts, users and settings
- `data/cards/`, `data/uploads/`, `data/designs/` and `data/logos/`
- `shared-cards/` with the active standard cards from the shared card folder
- `manifest.json` with the format version and the SHA-256 checksum of each file

Not included are `config.toml` with its credentials, `data/secret.key`, the log and lock files of the background runs, old migration copies and running sessions. Credentials are included only if they are already in the database (password hashes, encrypted Wavelog tokens). If a different key applies at the destination, users must enter their Wavelog token again. The archive contains email addresses and valid confirmation links.

**Restore a backup** takes two steps. **Check archive** uploads the archive, in chunks if needed, so `upload_max_filesize` and `post_max_size` need not be raised. Rejected are incomplete, damaged and repacked archives, archives with a newer format version or unknown tables and columns, and in `local` mode backups without an active administrator. The page then compares the current state with the backup. Data is overwritten only after ticking the box and choosing **Replace data now**.

- The checked archive is in `data/sicherung-tmp/` and is valid for one hour. The next visit to the page deletes expired leftovers. About twice the archive size should be free in the data directory.
- Restoring does not run while a background run is active. If replacing fails, the previous data is kept.
- Only records are taken over; the installed version creates the schema. Afterwards all sessions are ended.
- Missing standard cards are added again. Existing files in the shared card folder stay unchanged.

## Help

Every operator page, registration, the preview and the confirmation page offer **Help for this page** in German and English. Confirmation pages in other languages show it in English. The sign-in page and `/request` do not show this help. Question marks at individual fields show a short hint. The **Manual** is in the menu at `/handbuch`, in German and English. A more detailed German version is in [`docs/handbuch.md`](docs/handbuch.md).

## Tests

```bash
php tests/run.php
```

The tests mock Wavelog, QRZ and SMTP, use a local simulated IMAP server and call no real external services.

## Licence

QSL-Mail is licensed under the GNU General Public License version 3 (GPL-3.0). The full licence text is in [`LICENSE`](LICENSE).

Bundled flags and fonts keep their own licences. The flags are under the MIT licence, see `public/static/flags/LICENSE.txt`. The fonts are under the licences in `assets/fonts/`.
