# fb-ical-proxy

A small PHP proxy that serves your Facebook events iCal feed so Apple Calendar
(iOS/macOS) can subscribe to it. It fetches the feed with browser-like headers,
caches it for 15 minutes, and falls back to the last good copy if Facebook fails.

Runs on `php:8.4-apache` in Docker.

## Configuration

Configuration lives in a `.env` file (not committed), which `compose.yaml`
passes to the container as environment variables. Create it from the template:

```sh
cp .env.example .env
```

| Variable        | Meaning                                                    |
|-----------------|------------------------------------------------------------|
| `FB_URL`        | Your Facebook iCal feed URL (keep it secret), required     |
| `ACCESS_TOKEN`  | Shared secret required as `?t=...` on every request, required |
| `CACHE_TTL`     | How long a cached copy is fresh, in seconds (default 900)  |
| `FETCH_TIMEOUT` | Timeout for the Facebook request, in seconds (default 15)  |
| `USER_AGENT`    | User-Agent sent to Facebook (default: a desktop Firefox)   |

Generate a new token with:

```sh
php -r 'echo bin2hex(random_bytes(16)), PHP_EOL;'
# or, without PHP installed:
openssl rand -hex 16
```

After changing `.env`, recreate the container so it picks up the new values
(`docker compose restart` is not enough):

```sh
docker compose up -d
```

`index.php` is mounted into the container read-only, so edits to the code take
effect on the next request — no rebuild or restart needed.

## Start

```sh
docker compose up -d
```

This runs the stock `php:8.4-apache` image (no build step) with production PHP
settings from `php-prod.ini` and `index.php` mounted from this directory, so
run it from the project directory. The proxy is then available at:

```
http://localhost:8080/?t=YOUR_ACCESS_TOKEN
```

Change the host port in `compose.yaml` (`8080:80`) if you want a different one.

## Stop / start / restart

```sh
docker compose stop
docker compose start
docker compose restart
```

## Remove the container

```sh
docker compose down
```

## Update the PHP image

```sh
docker compose pull && docker compose up -d
```

## Status and logs

```sh
docker compose ps        # is it running?
docker compose logs -f   # Apache access/error log, incl. "fbcal: fetch failed" messages
```

## Test

```sh
# Should return 200 and a body starting with BEGIN:VCALENDAR
curl -i "http://localhost:8080/?t=YOUR_ACCESS_TOKEN"

# Headers only
curl -I "http://localhost:8080/?t=YOUR_ACCESS_TOKEN"

# Wrong/missing token should return 403
curl -i "http://localhost:8080/"
```

Response codes:

- `200` – calendar served (fresh or cached)
- `403` – missing or wrong token
- `500` – `FB_URL` or `ACCESS_TOKEN` is not set
- `502` – Facebook fetch failed and there is no cached copy yet

## Shell into the container

```sh
docker compose exec fb-ical-proxy bash
```

The cache lives in the container's temp dir (`/tmp/fbcal-*.ics`). It is lost
when the container is removed, which is fine — it's rebuilt on the next request.

## Subscribing in Apple Calendar

Expose the container over HTTPS (e.g. behind a reverse proxy such as Caddy,
Traefik or nginx), then subscribe to:

```
https://your-domain.tld/?t=YOUR_ACCESS_TOKEN
```

- **macOS:** Calendar → File → New Calendar Subscription…
- **iOS:** Settings → Calendar → Accounts → Add Account → Other → Add Subscribed Calendar
