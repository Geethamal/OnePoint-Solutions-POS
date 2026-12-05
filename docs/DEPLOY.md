# Putting the POS online (cPanel)

Do this once. For later updates, only steps 5 and 6 are needed (keep your existing `config.php`).

## 1. PHP version
cPanel → **MultiPHP Manager** (or "Select PHP Version") → choose the **newest PHP 8.x** for your domain.
Make sure the extensions **pdo_mysql** and **mbstring** are ticked.

## 2. HTTPS
cPanel → **SSL/TLS Status** → run **AutoSSL** so the domain has a certificate. The site forces HTTPS.

## 3. Database
cPanel → **MySQL® Databases**:
1. Create a database, e.g. `pos` (cPanel names it `youruser_pos`).
2. Create a user, e.g. `posapp`, with a long random password (use the generator). Save it in your password manager.
3. **Add user to database** → tick only **SELECT, INSERT, UPDATE, DELETE**. The app never needs more.

cPanel → **phpMyAdmin** → select the database → **Import** → choose `database/001_schema.sql` → Go. Then import `database/002_expenses.sql`, `database/003_leaflets.sql` and `database/004_total_price.sql` the same way, in that order.

## 4. Create the config file on the server
cPanel → **File Manager**. In your home folder (the one that *contains* `public_html`, not inside it):
1. Create a folder `pos-app`.
2. Upload and extract `pos-app.zip` into it (step 5 creates this zip).
3. Copy `pos-app/config.example.php` to `pos-app/config.php` and edit it:
   - `name` = `youruser_pos`, `user` = `youruser_posapp`, `pass` = the password from step 3
   - keep `secure_cookies => true` and `debug => false`
4. Set permissions of `config.php` to **600**.

## 5. Build the upload files (on your computer)
```
powershell -ExecutionPolicy Bypass -File scripts\build-deploy.ps1
```
This runs the money tests, builds the website and creates `dist\public_html.zip` and `dist\pos-app.zip`.
Put your logo at `frontend\public\logo.png` before building.

## 6. Upload
File Manager:
- `public_html.zip` → upload into `public_html`, **Extract**, then delete the zip.
- `pos-app.zip` → upload into `pos-app`, **Extract** (overwrite), then delete the zip. Do **not** delete `config.php`.

## 7. Create the first admin account
cPanel → **Terminal** (if your host offers it):
```
php ~/pos-app/cli/create-user.php admin admin
```
If there is no Terminal, ask Claude for a one-time setup method. **Don't** leave a setup page lying around on the website.

## 8. Check
- Open `https://yourdomain/` → login page appears.
- `https://yourdomain/api/auth/me` → shows `{"user":null,...}`.
- `https://yourdomain/pos-app/config.php` → must **not** exist (404). config.php is outside the website.
- Log in, then in **Settings**: shop details, real prices, and the next invoice/quotation numbers.

## Backups
cPanel → **Backup** → download a database backup weekly (or use the host's automatic backups).
Once a month, test restoring a backup into a spare database so you know it works.
