# Install OpenWeb PBX 1.0.34 on Debian 13

The 1.0.34 candidate provides a full standalone package for clean Debian 13 amd64. Check the package SHA-256 before extracting it into a new directory. Run `sudo ./install.sh` from the extracted package and use the setup address shown by the installer. The guided setup provisions PostgreSQL, FreeSWITCH, the web app, and the independent update worker. An existing version is unnecessary for a clean installation.

Follow the managed-address verification in setup, then sign in to the PBX and open **System → Software Updates** to confirm the installed version. For an existing PBX use a qualified signed release offer from that page. Keep the current server and its backups available until the update, registration and calling checks pass.

Debian 1.0.34 adds API 2.2.0, hosted subscription provisioning and date-based DID routing. Hosted signup stays off on a new installation. See [Hosted plans](hosted-plans.md), [scheduled DID destinations](did-scheduled-destinations.md) and the [API overview](reseller-api-v2.md).
