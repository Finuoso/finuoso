# Security policy

Finuoso stores people's complete financial picture, so reports are taken seriously.

## Reporting a vulnerability

Please **do not open a public issue** for a security problem. Use GitHub's private
vulnerability reporting ("Security" tab → "Report a vulnerability") on this repository.
If that is unavailable, email the maintainer at the address on the maintainer's GitHub profile.

Include what you found, the version (Settings → About), and steps to reproduce. You will get
an acknowledgement within a few days. Please allow reasonable time for a fix before any
public disclosure.

## Supported versions

Security fixes land on the latest release. Self-hosters should stay on a current release
tag; upgrade notes are in `docs/upgrade-notes.md`.

## Scope

In scope: the application code, the published container images and the example Compose
files. Out of scope: a self-hoster's own host, reverse proxy, DNS or mail provider
configuration.
