# Houdini Package Server

## Why?
I maintain a few Houdini packages, and as a long-term Linux user I never liked it when files weren't managed by a package manager. While poking around the new Houdini Launcher, I noticed it could accept additional repository URLs and the format was quite straightforward, so I decided to implement a repository server for it.

## How to configure
### Manually
The app requires the `DATA_PATH` environment variable and must be placed at the domain's root, with all URLs routed to `index.php`.
`ADMIN_USER` and `ADMIN_PASS` may be set for upload/delete authentication. Otherwise, no authentication is performed.
`READ_TOKEN` may be set for download authentication. Otherwise, no authentication is performed.
`INSTANCE_NAME` may be set to customize the web UI name, defaults to `Houdini Package Server` if not set.

### With Docker
An example `docker-compose.yml` is provided. For a production deployment, it should be put behind an SSL-capable reverse proxy, with `BASE_URL` set to the publicly accessible URL root.

## How to use
### Preparing a package
The server accepts ZIP archives containing a `{packageName}.json` file at the archive root. The JSON file must include a `version` field.

### Uploading packages
The web interface has an HTML form. Alternatively, packages can be uploaded using cURL or any other HTTP client capable of sending multipart form data:
```bash
curl -X POST "http://example.com/" \
  -F "file=@./my-package.zip" \
  -F "display_name=My Package" \
  -F "info_url=https://github.com/example/my-package" \
  -F "description=Package description"
```
Or, if password protected:
```bash
curl -u "ADMIN_USER:ADMIN_PASS" \
  -X POST "http://example.com/" \
  -F "file=@./my-package.zip" \
  -F "display_name=My Package" \
  -F "info_url=https://github.com/example/my-package" \
  -F "description=Package description"
```

### Downloading packages
The index endpoint must be added to the Launcher's `Package_Source_Urls` setting:
```ini
Package_Source_Urls=https://www.sidefx.com/download/download-labs/packages/, "http://example.com/index.json"
```
Or, if token protected:
```ini
Package_Source_Urls=https://www.sidefx.com/download/download-labs/packages/, "http://example.com/index.json?token=READ_TOKEN"
```
On Linux, the configuration file may be found at `~/.config/sidefx/launcher.conf`.
