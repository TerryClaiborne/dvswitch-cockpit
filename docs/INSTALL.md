# Install AllTune2 Cockpit

AllTune2 Cockpit (formerly DVSwitch Cockpit) is a PHP/Apache status dashboard for ASL3 systems. It supports AllTune2's eight native digital backends and compatible legacy DVSwitch installations. It does not connect or disconnect networks.

## Fresh installation

Use a root shell or an account with permission to create the checkout under `/var/www/html`:

```bash
cd /var/www/html
git clone https://github.com/TerryClaiborne/dvswitch-cockpit.git dvswitch_cockpit
cd dvswitch_cockpit
sudo ./setup_dvswitch_cockpit.sh
```

Open `http://YOUR-NODE-IP/dvswitch_cockpit/` (or the configured HTTPS URL).

The installer runs in place, checks dependencies and the native and legacy adapters, provisions the private authentication and writable cache directories, and validates sudoers and Apache integration. DVSwitch is optional. Legacy restart permissions are limited to the supported bridge services; native audio is monitoring-only.

## Updating an existing installation

```bash
cd /var/www/html/dvswitch_cockpit
git pull origin main
sudo ./setup_dvswitch_cockpit.sh
```

Use the checkout owner's account for Git operations. Older web-owned installations are converted to root-owned source by setup. Do not blindly reset or clean a checkout with local changes. Protect the existing installation before resolving conflicts. Normal setup preserves authentication, history and subscriber lookup data, and prints a protected integration recovery path. Check that the dashboard and runtime API work after setup. See [README.md](../README.md) for recovery, authentication and troubleshooting details.

## Native and legacy integration

Native monitoring detects BMTD, TGIFD, IPSC3D, M17D, P25D, NXDND, YSFD and DSTARD in the AllTune2 production tree `/var/www/html/alltune2`. Compatible legacy status sources and logs are read when present; DVSwitch databases and bridge configuration are not modified.

## Runtime/cache location

Generated files reside under `/var/www/html/dvswitch_cockpit/data/cache/`. Setup imports supported older cache files only when the destination does not already exist. Authentication resides under `data/private/`; it and the runtime cache are excluded from Git and protected from direct browser access.
