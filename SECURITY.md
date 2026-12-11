# Security

## Reporting a vulnerability

Email **support@charchy.krd** with "Security" in the subject: what you found, how to reproduce it, and the version. Or use **Report a vulnerability** under this repository's Security tab. Please don't open a public issue for a vulnerability. We will reply, and tell you when a fix ships.

That covers this package and the Charchy Send API it talks to.

## Supported versions

| Version | Supported |
|---|---|
| 0.1.x | Yes — fixes ship as 0.1.x patches |
| Older | — |

Until 1.0, only the latest minor version gets fixes.

## What the package does to keep your key safe

- The key is read from config when a request is made, and never appears in an exception message: a value that isn't a key is described by its length only, and network errors have the key masked (`chy_live_…1a2b`).
- Requests go only to an `https://` base URL (plain `http://` only for localhost), redirects are never followed, and addresses and idempotency keys with line breaks or control characters are refused before anything is sent.
- Webhook signatures are compared in constant time, against the raw body, with a 5-minute replay window; every signature is checked during a secret rotation.
- Releases are signed git tags; Packagist builds each version from its tag on GitHub, so what you install is exactly the tagged commit.
