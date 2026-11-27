# Free Render Deployment Guide (PorSca API)

This setup runs `PorSca_POS_API` on **Render Free** (Docker, PHP 8.3 + Apache) and supports both:
- **Mode A — Zero extra accounts (SQLite):** auto-migrates and seeds the baseline catalog + admin on boot (resets to baseline whenever Render sleeps/redeploys).
- **Mode B — Persistent Free MySQL (TiDB Cloud Serverless or Aiven Free MySQL):** keeps all sales, inventory, and user accounts across restarts/redeploys.

---

## Step 1 — Deploy on Render (Free, no credit card)

1. Push the `staging` branch containing `Dockerfile`, `docker/render-entrypoint.sh`, and `render.yaml` to GitHub.
2. Sign in to [render.com](https://render.com) with GitHub.
3. Click **New + → Blueprint**, select the `PorSca_POS_API` repo, and pick branch `staging` (or **New + → Web Service → Docker**).
4. Set the required secret environment variables when prompted:
   - `APP_KEY` — run `php artisan key:generate --show` locally and paste the `base64:...` value.
   - `ADMIN_EMAIL` — e.g. `admin@porsca.test`
   - `ADMIN_PASSWORD` — strong admin password
   - `PAYMONGO_SECRET_KEY` — your PayMongo sandbox `sk_test_...` key
   - `PAYMONGO_WEBHOOK_SECRET` — your PayMongo sandbox `whsk_...` secret
5. Deploy and verify `https://<your-service>.onrender.com/api/v1/health` returns HTTP `200` with `"status": "ok"`.

---

## Step 2 — Choose Database Mode

### Mode A: Zero extra accounts (SQLite — default)
Already pre-configured in `render.yaml`:
```dotenv
DB_CONNECTION=staging
STAGING_DB_CONNECTION=sqlite
STAGING_DB_DATABASE=/var/www/html/database/porsca_staging.sqlite
AUTO_SEED=true
```
No extra services needed.

### Mode B: Persistent Free MySQL (TiDB Cloud Serverless or Aiven)
1. Create a free MySQL cluster at [tidbcloud.com](https://tidbcloud.com) (Serverless tier, Singapore region, no credit card) or [aiven.io](https://aiven.io) (Free MySQL).
2. Create a database (e.g. `porsca_staging`) and copy its connection details.
3. In **Render → your service → Environment**, update/add these variables:
   ```dotenv
   DB_CONNECTION=staging
   STAGING_DB_CONNECTION=mysql
   STAGING_DB_HOST=<your-tidb-or-aiven-host>
   STAGING_DB_PORT=4000
   STAGING_DB_DATABASE=porsca_staging
   STAGING_DB_USERNAME=<your-db-user>
   STAGING_DB_PASSWORD=<your-db-password>
   MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt
   AUTO_SEED=true
   ```
   *(For TiDB Cloud, port is `4000`; for Aiven, use the port shown in Aiven's connection screen.)*
4. Save changes — Render redeploys, runs `php artisan migrate --force`, seeds the baseline catalog once if empty, and keeps all future data persistent.

---

## Step 3 — Connect `staging-api.porsca.online`

1. In **Render → your service → Settings → Custom Domains**, click **Add Custom Domain** and enter:
   ```text
   staging-api.porsca.online
   ```
2. In your domain registrar's DNS settings for `porsca.online`:
   - **Delete** the old `A` record for `staging-api` (`32.236.152.75`).
   - **Add** a `CNAME` record:
     - **Host / Name:** `staging-api`
     - **Target / Value:** `<your-service>.onrender.com` (the exact value Render displays)
3. Click **Verify** in Render — Render issues the free HTTPS certificate automatically (usually 1–5 minutes).
4. Confirm:
   ```bash
   curl --fail https://staging-api.porsca.online/api/v1/health
   ```
   Once this returns `200 OK`, the existing Android APK pointed at `https://staging-api.porsca.online/api/v1` works immediately.

---

## Optional — Prevent Free-Tier Sleep During Demos / QA

Render's free plan spins down after 15 minutes of inactivity. To keep it warm during demos or QA:
- Create a free monitor at [cron-job.org](https://cron-job.org) or [uptimerobot.com](https://uptimerobot.com) that sends `GET https://staging-api.porsca.online/api/v1/health` every **10 minutes**.
