# Backend live on Hostinger (manual, first time)

Example names used below — change them to yours:
- Backend address: `https://api.rncx.eu`
- Frontend address: `https://rncx.eu`

---

## Step 1 — Subdomain for the backend
hPanel → **Domains → Subdomains** → create `api` (gives `api.rncx.eu`).
Then hPanel → **Security → SSL** → make sure `api.rncx.eu` has SSL (https).

Open **File Manager** and note the folder Hostinger made for the subdomain
(something like `domains/rncx.eu/public_html/api` or `domains/api.rncx.eu/public_html`).
Below this is called **SUBDOMAIN FOLDER**.

## Step 2 — PHP version
hPanel → **Advanced → PHP Configuration** → PHP **8.2 or newer**.

## Step 3 — Database
hPanel → **Databases → MySQL Databases** → create a database + user + password.
Write down the 3 names (they start with `u123456789_`).

## Step 4 — Zip the project on your computer
Zip the folder `E:\LPG System\lpg-retailer` **without**:
`vendor`, `node_modules`, `.env`, `storage/logs/*.log`.

## Step 5 — Upload
File Manager → go to your home folder (`/home/u123456789/`) → create folder `lpg-backend`
→ upload the zip into it → Extract. (The code stays OUTSIDE public_html, so nobody can open `.env` in a browser.)

## Step 6 — SSH commands
hPanel → **Advanced → SSH Access** → enable → connect (it shows the command and password).

```bash
cd ~/lpg-backend
composer install --no-dev --optimize-autoloader
cp .env.production.example .env
nano .env          # fill APP_URL, FRONTEND_URL, DB_DATABASE, DB_USERNAME, DB_PASSWORD; Ctrl+O save, Ctrl+X exit
php artisan key:generate
php artisan migrate --force
php artisan app:create-admin
php artisan config:cache
php artisan route:cache
chmod -R 775 storage bootstrap/cache
```

## Step 7 — Point the subdomain to Laravel's `public` folder
```bash
rm -rf SUBDOMAIN_FOLDER                     # e.g. rm -rf ~/domains/rncx.eu/public_html/api
ln -s ~/lpg-backend/public SUBDOMAIN_FOLDER # e.g. ln -s ~/lpg-backend/public ~/domains/rncx.eu/public_html/api
```

## Step 8 — Test the backend
- `https://api.rncx.eu/up` → green "Application up" page
- `https://api.rncx.eu/api/customers` → `{"status":false,"message":"Your session has ended. Please log in again."}` (correct: needs login)

## Step 9 — Connect the frontend
In `E:\LPG System\lpg-erp-system\.env.production`:
```
REACT_APP_API_URL=https://api.rncx.eu/api
```
Then `git add .`, `git commit`, `git push` → Hostinger rebuilds the frontend.

## Step 10 — Log in
Open `https://rncx.eu` → login with the email/password from `app:create-admin`.

---

## After every backend code change
Upload changed files (or `git pull` once the repo is connected), then over SSH:
```bash
cd ~/lpg-backend
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache
php artisan route:cache
```

## Problems
| You see | Fix |
|---|---|
| 500 error | `storage/logs/laravel-*.log` on the server shows the reason |
| "CORS" error in browser console | `FRONTEND_URL` in server `.env` must match the site exactly (https, no `/` at end), then `php artisan config:cache` |
| Login works but every page logs out | Authorization header blocked: check `public/.htaccess` was uploaded |
| Changed `.env` but nothing changed | run `php artisan config:cache` again |
