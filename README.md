# Pop the Bubbles

A bubble-popping game made with HTML, CSS, JavaScript, and a small PHP/MySQL account API.

## Run with XAMPP

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. In phpMyAdmin (`http://localhost/phpmyadmin`), create a database named `pop_bubbles`.
   The API creates and updates its account, profile, progress, and game-history tables the first time it is used.
3. Open `http://localhost/pop-the-bubbles%20game/` in your browser. Account features require the game to be served through Apache; opening `index.html` directly still allows play but not sign-in or saved progress.
4. Create an account with a 3–24 character username (letters, numbers, and underscores), a display name, a valid email address, and a password of 8–72 bytes.

XAMPP's default local MySQL connection is `127.0.0.1`, user `root`, and an empty password. To use different settings, configure the PHP environment variables `DB_HOST`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` for Apache before starting it.

## Password reset email

Password reset uses a single-use link that expires after 30 minutes. To send reset emails:

1. Configure XAMPP's `C:\xampp\sendmail\sendmail.ini` with your email provider's SMTP host, port, TLS/auth settings, username, app password, and sender address. Do not put these credentials in this project or share them in chat.
2. In `C:\xampp\php\php.ini`, configure the `[mail function]` `sendmail_path` to use `C:\xampp\sendmail\sendmail.exe -t`.
3. Configure Apache environment variables in `C:\xampp\apache\conf\extra\httpd-xampp.conf`:

   ```apache
   SetEnv MAIL_FROM "your-verified-sender@example.com"
   SetEnv APP_BASE_URL "http://localhost/pop-the-bubbles%20game"
   ```

4. Restart Apache in the XAMPP Control Panel. Keep MySQL running as well.

Use the public HTTPS URL for `APP_BASE_URL` when deploying outside local development. Without a working SMTP configuration, reset requests show an email-delivery configuration error.

## Accounts and saved games

- Passwords are stored as PHP password hashes, not as plain text.
- Signed-in players' unfinished runs are saved as they play and can be resumed after signing in again.
- The signed-in player's profile is private and is available by selecting their avatar in the header.
- Players can edit their display name, email, and bio and upload a JPEG, PNG, or WebP profile picture up to 2 MB.
- Profile pictures are stored in the database and served only to the signed-in account owner.
- Completed runs update the player's best score and are listed in their game history. The history starts recording runs after this feature is installed; older runs cannot be reconstructed.
- Use **Forgot password?** on the sign-in form to email a single-use password reset link to the registered address.
- An unfinished run is cleared when it ends.
- Use **Sign out** to end the account session in the browser.

The game uses Google Fonts when an internet connection is available and falls back to system fonts otherwise.
