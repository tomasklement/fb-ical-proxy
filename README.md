# fb-ical-proxy

A small PHP proxy that serves your Facebook events iCal feed so Apple Calendar
(iOS/macOS) can subscribe to it. It fetches the feed with browser-like headers,
caches it for 15 minutes, and falls back to the last good copy if Facebook fails.

Runs on `php:8.4-apache` in Docker. The production image is published to
`ghcr.io/tomasklement/fb-ical-proxy`.

## Configuration

Configuration lives in a `.env` file (not committed), which the compose files
pass to the container as environment variables. Create it from the template:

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
openssl rand -hex 16
```

After changing `.env`, recreate the container so it picks up the new values
(`docker compose restart` is not enough):

```sh
docker compose up -d
```

## Local development

```sh
docker compose up -d --build
```

This builds the `dev` stage of the `Dockerfile` and mounts `index.php` from
this directory, so edits to the code take effect on the next request. The proxy
is then available at:

```
http://localhost:8080/?t=YOUR_ACCESS_TOKEN
```

Common commands:

```sh
docker compose ps             # is it running?
docker compose logs -f        # Apache access/error log, incl. "fbcal: fetch failed" messages
docker compose exec app bash  # shell into the container
docker compose down           # stop and remove the container
```

To try the production image locally:

```sh
docker build -t fb-ical-proxy:prod .
docker run --rm --env-file .env -p 8080:8080 fb-ical-proxy:prod
```

## Deployment on a server

Every push to `main` runs the GitHub workflow in
`.github/workflows/docker.yml`, which builds the `prod` stage (for amd64 and
arm64) and publishes it as `ghcr.io/tomasklement/fb-ical-proxy:latest`.

The production image has the code baked in, uses the production `php.ini`,
runs as the non-root user `www-data` and listens on port 8080.

On the server you only need two files in one directory:

- `compose.prod.yaml`
- `.env` (see [Configuration](#configuration))

Start it:

```sh
docker compose -f compose.prod.yaml up -d
```

The container listens on `127.0.0.1:8081` only. Put a reverse proxy in front
of it to add HTTPS, e.g. with Caddy:

```
cal.your-domain.tld {
    reverse_proxy 127.0.0.1:8081
}
```

Update to the latest image:

```sh
docker compose -f compose.prod.yaml pull
docker compose -f compose.prod.yaml up -d
```

Status and logs:

```sh
docker compose -f compose.prod.yaml ps
docker compose -f compose.prod.yaml logs -f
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

On the server use port 8081 (or the public HTTPS address).

Response codes:

- `200` – calendar served (fresh or cached)
- `403` – missing or wrong token
- `500` – `FB_URL` or `ACCESS_TOKEN` is not set
- `502` – Facebook fetch failed and there is no cached copy yet

## Notes

- **Access token and logs:** the token travels in the URL because Apple
  Calendar can only subscribe to a plain URL. The container's access log
  records the path without the query string, so the token is not written to
  the logs. If your reverse proxy writes its own access log, the token will
  appear there.
- **Cache:** lives in the container's temp dir (`/tmp/fbcal-*.ics`). It is lost
  when the container is recreated, which is fine — it's rebuilt on the next
  request.

## Subscribing in Apple Calendar

Subscribe to the public HTTPS address of the proxy:

```
https://cal.your-domain.tld/?t=YOUR_ACCESS_TOKEN
```

- **macOS:** Calendar → File → New Calendar Subscription…
- **iOS:** Settings → Calendar → Accounts → Add Account → Other → Add Subscribed Calendar
