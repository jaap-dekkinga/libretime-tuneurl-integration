# Deployment guide

How to install LibreTime with Docker and apply the TuneURL patch from this repository. This is the Markdown version of the original README and of [Libretime-TuneURL-integration.pdf](../Libretime-TuneURL-integration.pdf), with corrections noted inline.

> This procedure patches **running** containers. Recreating a container removes the patch; repeat part 3 after every `docker-compose up` that recreates `legacy` or `analyzer`. See [known issues KI-4](known-issues.md#ki-4-patch-is-applied-with-docker-cp-into-stock-images).

## Prerequisites

- Ubuntu host with Docker and Docker Compose, up to date.
- A DNS name and TLS certificate for the station (the demo uses `*.tuneurl-demo.com`).
- `Trigger-Audio.mp3` (the TuneURL trigger sound) and access to the TuneURL account used by the integration.

## 1. Install LibreTime (Docker)

Set the version:

```bash
echo LIBRETIME_VERSION="4.2.0" > .env
source .env
```

Download the compose files:

```bash
wget "https://raw.githubusercontent.com/libretime/libretime/$LIBRETIME_VERSION/docker-compose.yml"
wget "https://raw.githubusercontent.com/libretime/libretime/$LIBRETIME_VERSION/docker/nginx.conf"
wget "https://raw.githubusercontent.com/libretime/libretime/$LIBRETIME_VERSION/docker/config.template.yml"
```

Generate passwords. Never commit the resulting `.env` or `config.yml`; both are in `.gitignore`. In a clone of this repository, start from `.env.example` and the repository's `config.template.yml`, which also has the `tuneurl` section.

```bash
cat >> .env <<EOF
# Postgres
POSTGRES_PASSWORD=$(openssl rand -hex 16)
# RabbitMQ
RABBITMQ_DEFAULT_PASS=$(openssl rand -hex 16)
# Icecast
ICECAST_SOURCE_PASSWORD=$(openssl rand -hex 16)
ICECAST_ADMIN_PASSWORD=$(openssl rand -hex 16)
ICECAST_RELAY_PASSWORD=$(openssl rand -hex 16)
# TuneURL (ask TuneURL for the account id; never commit it)
TUNEURL_UID=<your TuneURL uid>
TUNEURL_API_URL=https://pnz3vadc52.execute-api.us-east-2.amazonaws.com/dev
EOF

bash -a -c "source .env; envsubst < config.template.yml > config.yml"
```

If you downloaded the upstream `config.template.yml`, add the TuneURL section to `config.yml` by hand:

```yaml
tuneurl:
  uid: <your TuneURL uid>
  api_url: https://pnz3vadc52.execute-api.us-east-2.amazonaws.com/dev
```

Without it the TuneURL dialog shows "TuneURL is not configured on this server".

> **Hosts that run from a git checkout of this repository:** `config.yml` used to be tracked. The first `git pull` after it was removed deletes the file from the working tree. Copy it somewhere safe before pulling, put it back afterwards, and change the passwords in it (see [KI-2](known-issues.md#ki-2-shared-account-id-and-generated-secrets-are-committed-to-a-public-repository)).

## 2. Configure streaming for TuneURL

TuneURL detection needs an MP3 stream. In `config.yml`, in the Icecast `outputs` section, change the first stream from Ogg to MP3 and enable the second stream:

```yaml
audio:
  format: mp3
  bitrate: 256
```

Initialise the database and start:

```bash
docker-compose run --rm api libretime-api migrate
docker-compose up -d
docker-compose ps
docker-compose logs -f
```

Log in with `admin` / `admin`, change the password at once, and set station details under **Settings > General**.

## 3. Apply the TuneURL patch

### 3.1 Database column

LibreTime uses **PostgreSQL**. (The original PDF says "mysql container"; that is wrong for LibreTime. MySQL is only used by the separate fingerprint POC server.)

```bash
docker-compose exec postgres psql -U libretime -d libretime \
  -c 'ALTER TABLE cc_playlistcontents ADD COLUMN IF NOT EXISTS tuneurl_id INTEGER NULL;'
```

Adjust user and database name to the values in your `config.yml`.

### 3.2 Copy patched files into the containers

Get container ids with `docker-compose ps`, or use the compose service names as below. Run from the repository root.

**legacy container** (paths inside the container are under `/var/www/html/`):

| Repo file | Container path |
| --- | --- |
| `legacy/application/views/scripts/playlist/playlist.phtml` | `application/views/scripts/playlist/playlist.phtml` |
| `legacy/application/views/scripts/playlist/update.phtml` | `application/views/scripts/playlist/update.phtml` |
| `legacy/public/js/airtime/dashboard/dashboard.js` | `public/js/airtime/dashboard/dashboard.js` |
| `legacy/public/js/airtime/library/spl.js` | `public/js/airtime/library/spl.js` |
| `legacy/public/js/airtime/library/library.js` | `public/js/airtime/library/library.js` |
| `legacy/public/css/playlist_builder.css` | `public/css/playlist_builder.css` |
| `legacy/public/images/loader.gif` | `public/images/loader.gif` |
| `legacy/application/models/RabbitMq.php` | `application/models/RabbitMq.php` |
| `legacy/application/models/Playlist.php` | `application/models/Playlist.php` |
| `legacy/application/models/StoredFile.php` | `application/models/StoredFile.php` |
| `legacy/application/common/TuneUrl.php` | `application/common/TuneUrl.php` |
| `legacy/application/configs/conf.php` | `application/configs/conf.php` |
| `legacy/application/controllers/PlaylistController.php` | `application/controllers/PlaylistController.php` |
| `legacy/application/models/airtime/CcFiles.php` | `application/models/airtime/CcFiles.php` |
| `legacy/application/modules/rest/controllers/MediaController.php` | `application/modules/rest/controllers/MediaController.php` |
| `legacy/application/services/MediaService.php` | `application/services/MediaService.php` |
| `legacy/application/models/airtime/om/BaseCcBlockcontents.php` | `application/models/airtime/om/BaseCcBlockcontents.php` |
| `legacy/application/models/airtime/om/BaseCcBlockcontentsPeer.php` | `application/models/airtime/om/BaseCcBlockcontentsPeer.php` |
| `legacy/application/models/airtime/om/BaseCcPlaylistcontents.php` | `application/models/airtime/om/BaseCcPlaylistcontents.php` |
| `legacy/application/models/airtime/om/BaseCcPlaylistcontentsPeer.php` | `application/models/airtime/om/BaseCcPlaylistcontentsPeer.php` |
| `legacy/application/models/airtime/map/CcPlaylistcontentsTableMap.php` | `application/models/airtime/map/CcPlaylistcontentsTableMap.php` |

```bash
LEGACY=$(docker-compose ps -q legacy)
docker cp legacy/application/views/scripts/playlist/playlist.phtml \
  "$LEGACY":/var/www/html/application/views/scripts/playlist/playlist.phtml
# …repeat for each row in the table
```

**analyzer container** (paths under `/src/libretime_analyzer/`):

| Repo file | Container path |
| --- | --- |
| `analyzer/libretime_analyzer/message_listener.py` | `message_listener.py` |
| `analyzer/libretime_analyzer/pipeline/pipeline.py` | `pipeline/pipeline.py` |
| `analyzer/libretime_analyzer/pipeline/analyze_replaygain.py` | `pipeline/analyze_replaygain.py` |
| `analyzer/libretime_analyzer/pipeline/_ffmpeg.py` | `pipeline/_ffmpeg.py` |

Restart the analyzer after copying: `docker-compose restart analyzer`.

### 3.3 Upload and fix the trigger sound

1. Upload `Trigger-Audio.mp3` with the **Upload** button in LibreTime. It should become library file id 1 (the UI falls back to `au_1`).
2. Correct its metadata (values from the original guide; check the id first):

```sql
UPDATE cc_files
SET mime='audio/mp3', ftype='audioclip', filepath='imported/1/Trigger-Audio.mp3',
    import_status=0, bit_rate=326395, sample_rate=11025, channels=2,
    length='00:00:01.44', cueout='00:00:01.44', filesize=58618
WHERE id=1;
```

## 4. TLS and reverse proxy (Apache)

Install Apache ([Ubuntu tutorial](https://ubuntu.com/tutorials/install-and-configure-apache)) and enable the proxy modules:

```bash
sudo a2enmod proxy proxy_http ssl
```

**Web UI** — `/etc/apache2/sites-available/libretime.example.org.conf` (replace host name and certificate paths):

```apache
<VirtualHost *:443>
    ServerName libretime.example.org
    SSLEngine on
    SSLCertificateFile    /path/to/certificate.cer
    SSLCertificateKeyFile /path/to/private.key
    <Location />
        ProxyPass        http://localhost:8080/
        ProxyPassReverse http://localhost:8080/
    </Location>
</VirtualHost>
```

**Stream over TLS** — add `Listen 8443` to `/etc/apache2/ports.conf` and create `/etc/apache2/sites-available/8443-to-8000.conf`:

```apache
<VirtualHost *:8443>
    ServerName libretime.example.org
    SSLEngine on
    SSLCertificateFile    /path/to/certificate.cer
    SSLCertificateKeyFile /path/to/private.key
    <Location />
        ProxyPass        http://localhost:8000/
        ProxyPassReverse http://localhost:8000/
    </Location>
    ErrorLog  ${APACHE_LOG_DIR}/8443-error.log
    CustomLog ${APACHE_LOG_DIR}/8443-access.log combined
</VirtualHost>
```

Enable and restart:

```bash
sudo a2ensite libretime.example.org 8443-to-8000
sudo systemctl restart apache2
```

## 5. Smoke test

1. Open **Playlists**, create a playlist with one track.
2. Click the track, then **TuneURL**. Enter a website and a pop-up message, then **Submit**.
3. Expect "TuneURL Created Successfully!" and a `Trigger-Audio_<id>` row before the track.
4. If you get *"Max number of TuneURL have been created…"*, see [KI-1](known-issues.md#ki-1-max-number-of-tuneurl-have-been-created-contact-the-service-desk-for-questions).
5. Play the playlist on air and check with a TuneURL-enabled app that the pop-up appears.

## Fingerprint POC server (optional)

The Spring Boot server in `src/` is not part of the LibreTime stack. It runs on the host with Java 8, Maven and MySQL (`poctuneurl` schema, dump in `db/`). Provision with the scripts in `setup-builder/`, then `./build.sh`, `./run.sh`, `./kill.sh`. It listens on port 8281.
