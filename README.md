# Kimia Darman

Fresh deployment foundation for the Kimia Darman platform on **Ubuntu Server 22.04 LTS**.

This repository is being built as a standalone deployment project. It is independent of cPanel and is designed around Docker Compose and Caddy.

## Planned capabilities

- Interactive installer that asks for the domain and ACME email.
- Automatic HTTPS certificates and HTTP-to-HTTPS redirection through Caddy.
- Persistent application and database storage.
- Pre-update backups and guarded update workflow.
- Uninstall command with an explicit data-retention choice.
- Health checks and operational commands.

## Current status

This is the initial deployment foundation. The complete storefront, administration workflows, and production data model are not yet included. Do not point a production domain at this project until the application implementation and deployment tests are complete.

## Requirements

- Ubuntu Server 22.04 LTS
- A domain with DNS A/AAAA records pointing to this server
- Inbound TCP ports 80 and 443 available
- A sudo-capable user

See [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) for the deployment plan and [docs/SECURITY.md](docs/SECURITY.md) for security notes.
