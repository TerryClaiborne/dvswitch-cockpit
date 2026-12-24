# AllTune2 Cockpit

## Modern Status Dashboard for ASL3 Digital Networks

- ✅ Built for ASL3 on Debian-based systems
- ✅ Supports AllTune2 native digital backends without requiring DVSwitch
- ✅ Retains legacy DVSwitch monitoring when available

AllTune2 Cockpit (formerly DVSwitch Cockpit) lets you see what is happening on your ASL3 node and digital networks. AllTune2 uses eight independent native digital backends and does not require DVSwitch, Analog_Bridge or MMDVM_Bridge. Cockpit monitors these native backends directly. Optional legacy DVSwitch monitoring remains available for stations that still use DVSwitch.

It gives you one clean place to see:

- current network / mode
- current talkgroup or target
- last heard station
- Gateway Activity
- Local Activity
- DMR ID to callsign lookup
- clickable QRZ callsign links
- YSF quality information when available
- light and dark themes with a remembered browser preference
- Analog_Bridge and MMDVM_Bridge restart buttons when using DVSwitch

---

## ✨ What AllTune2 Cockpit can do

With Cockpit, you can:

- see whether your node is on BrandMeister, TGIF, IPSC3, M17, YSF, D-Star, P25 or NXDN
- see the current talkgroup / target
- see recent Gateway Activity
- see recent Local Activity
- see DMR IDs resolved to callsigns when the DVSwitch subscriber database is available
- click resolved callsigns to open QRZ
- see YSF duration, loss, and BER when the backend provides it
- switch between dark and light themes, with the choice remembered in the browser
- restart Analog_Bridge, MMDVM_Bridge, or both when using DVSwitch

---

### Dark Theme

<p align="center">
  <a href="screenshot-dark.png">
    <img src="screenshot-dark.png" alt="AllTune2 Cockpit dark theme dashboard" width="850">
  </a>
</p>

### Light Theme

<p align="center">
  <a href="screenshot-light.png">
    <img src="screenshot-light.png" alt="AllTune2 Cockpit light theme dashboard" width="850">
  </a>
</p>

<p align="center">
  <em>AllTune2 Cockpit includes matching dark and light themes while preserving the color-coded activity and network information.</em>
</p>

---

## Native Digital Networks

AllTune2 Cockpit displays activity from all eight of AllTune2's native digital backends:

| Network | Backend |
|---|---|
| BrandMeister | BMTD |
| TGIF | TGIFD |
| IPSC3 | IPSC3D |
| M17 (M17, URF and VEX reflectors) | M17D |
| P25 | P25D |
| NXDN | NXDND |
| YSF/FCS | YSFD |
| D-Star | DSTARD |

See the active network, target, recent transmissions, audio settings and system information at a glance. DVSwitch is not required when using AllTune2's native backends. Cockpit recognizes M17, URF and VEX receive/transmit activity and retains verified reflector names when available. Native D-Star Gateway Activity shows RX during reception and the measured duration when the transmission ends.

If you still use DVSwitch, Cockpit can continue to display its activity and audio information. The bridge restart buttons are only available when applicable.

---

## 🚫 What AllTune2 Cockpit does not do

Cockpit is a monitoring dashboard. To connect or disconnect digital networks and change talkgroups or reflectors, use [AllTune2](https://github.com/TerryClaiborne/alltune2) or your existing DVSwitch controller.

Although the name has changed, the original GitHub repository, installation directory and browser address are the same. Existing users can update normally.

---

## 🚀 Fresh install

Install on your working ASL3 node with AllTune2 or DVSwitch:

```bash
cd /var/www/html
sudo git clone https://github.com/TerryClaiborne/dvswitch-cockpit.git dvswitch_cockpit
cd dvswitch_cockpit
sudo ./setup_dvswitch_cockpit.sh
```

Open:

```text
http://YOUR-NODE-IP/dvswitch_cockpit/
```

---

## 🔄 Update

```bash
cd /var/www/html/dvswitch_cockpit
sudo git pull origin main
sudo ./setup_dvswitch_cockpit.sh
```

Always run setup after updating. Your existing login settings and saved activity history are kept. Refresh the browser with Ctrl+F5 when finished.

If setup reports an error, keep the backup location it prints and contact support before attempting another installation.

---

## Apache Logging After ASL3 Updates

If an ASL3 update causes Cockpit to fill your Apache access log with repeated status requests, run setup again:

```bash
cd /var/www/html/dvswitch_cockpit
sudo ./setup_dvswitch_cockpit.sh
```

---

## 📂 Runtime/cache files

AllTune2 Cockpit stores generated runtime/cache files here:

```text
/var/www/html/dvswitch_cockpit/data/cache/
```

Typical generated files:

```text
dmr_subscribers.json
gateway_history.json
runtime_state.json
subscriber_ids.lastgood.csv
```

These files are generated locally and ignored by Git.

---

## 📡 DMR callsign lookup

Cockpit uses the normal DVSwitch subscriber database when available:

```text
/var/lib/dvswitch/subscriber_ids.csv
```

If that file exists and is valid, Cockpit builds its own local lookup cache in:

```text
/var/www/html/dvswitch_cockpit/data/cache/dmr_subscribers.json
```

If the subscriber database is missing, Cockpit still loads. It will show numeric DMR IDs instead of resolved callsigns.

To update the DVSwitch subscriber database, use the normal DVSwitch update process. On many systems:

```bash
sudo /opt/MMDVM_Bridge/dvswitch.sh update
sudo /opt/MMDVM_Bridge/dvswitch.sh reloadDatabase
```

To clear Cockpit's DMR lookup cache:

```bash
sudo rm -f /var/www/html/dvswitch_cockpit/data/cache/dmr_subscribers.json
```

---

## 🔁 Restart buttons

If you use DVSwitch, Cockpit can restart Analog_Bridge and MMDVM_Bridge. The buttons are not available when using AllTune2 native audio or when the services are unavailable. Setup takes care of the required permissions.

The installer creates:

```text
/etc/sudoers.d/dvswitch-cockpit-services
```

Verify it with:

```bash
sudo visudo -cf /etc/sudoers.d/dvswitch-cockpit-services
sudo visudo -c
sudo apache2ctl configtest
```

The restart buttons are limited to:

- `analog_bridge.service`
- `mmdvm_bridge.service`

If optional web login is enabled, the dashboard stays visible while logged out, but restart buttons are disabled until you sign in.

---

## 🔐 Optional web login and View Only mode

AllTune2 Cockpit includes optional web login protection for service restart controls.

This is disabled by default so normal local installs continue to work the same way after install or update.

The login protects the DVSwitch bridge restart buttons. You can still view activity without signing in.

When web login is disabled, Cockpit shows:

```text
No Login / Normal
```

When web login is enabled and you are logged out, Cockpit shows:

```text
View Only / Login
```

In View Only mode:

- the dashboard still loads
- Node Status still loads
- Gateway Activity still loads
- Local Activity still loads
- DMR callsign lookup and QRZ links still work
- restart buttons are disabled

When you sign in, Cockpit shows:

```text
Signed In / Logout
```

In Signed In mode:

- the dashboard works normally
- restart buttons are enabled only when the supported legacy audio runtime is available and active

Clicking Logout returns the dashboard to View Only mode.

---

## 🔑 Set or change the web login password

Run:

```bash
sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --set-admin-password
```

The setup script will ask for the password twice.

The password hash is created automatically and saved locally in:

```text
/var/www/html/dvswitch_cockpit/data/private/auth.ini
```

The plain password is **not** stored.

Normal setup/update does not ask for a web password and does not reset your existing web login settings.

---

## 🔓 Disable web login

To turn off web login:

```bash
sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --disable-auth
```

This sets Cockpit back to:

```text
No Login / Normal
```

The saved password hash is kept, so you can re-enable login later by running:

```bash
sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --set-admin-password
```

---

## 🔒 Web login config file

Your login settings are stored in:

```text
/var/www/html/dvswitch_cockpit/data/private/auth.ini
```

It contains:

```ini
DVSWITCH_COCKPIT_AUTH_ENABLED=0
DVSWITCH_COCKPIT_ADMIN_USER="admin"
DVSWITCH_COCKPIT_ADMIN_PASSWORD_HASH=""
```

Do **not** upload or commit the real `auth.ini` file.

This is a private file and is not accessible from your browser.

To confirm it is blocked from browser access:

```bash
curl -k -sS -o /dev/null -w "auth.ini HTTP %{http_code}\n" \
  https://127.0.0.1/dvswitch_cockpit/data/private/auth.ini
```

Expected:

```text
auth.ini HTTP 403
```

---

## 🌐 HTTPS, DDNS, and safe outside access

For access away from home, use a VPN such as Tailscale. Keep Cockpit on a trusted network; a password alone does not make it suitable for public internet access.

Recommended options:

- use Tailscale or another VPN for private outside access
- use a DDNS/domain hostname with a trusted HTTPS certificate
- avoid opening Cockpit directly to the public internet

A local IP address such as:

```text
https://YOUR-NODE-IP/dvswitch_cockpit/
```

may show a browser certificate warning. That is normal if Apache is using a self-signed certificate or a certificate for a different hostname.

A trusted certificate must match the hostname used in the browser.

For example, a Let's Encrypt certificate for:

```text
your-ddns-name.example.org
```

will not be trusted for:

```text
YOUR-NODE-IP
```

If the browser shows a certificate warning, check what certificate Apache is serving:

```bash
openssl s_client -connect your-ddns-name.example.org:443 -servername your-ddns-name.example.org </dev/null 2>/dev/null | openssl x509 -noout -subject -issuer -dates
```

Replace `your-ddns-name.example.org` with the real hostname you use in the browser.

If the certificate says `node.local`, `ssl-cert-snakeoil`, or another local/self-signed name, the browser warning is expected.

If the certificate says your router brand name, the router may be answering ports 80/443 instead of forwarding them to the node.

---

## 🧰 Troubleshooting

Check installed version:

```bash
cat /var/www/html/dvswitch_cockpit/VERSION
```

Check Git status:

```bash
cd /var/www/html/dvswitch_cockpit
git status --short
git log --oneline --decorate -5
```

Check the API:

```bash
curl -ksS https://127.0.0.1/dvswitch_cockpit/api/runtime_status.php
```

If the restart buttons are unavailable, check whether you are signed in and using DVSwitch rather than native AllTune2 audio.

Clear Cockpit runtime history:

```bash
sudo rm -f /var/www/html/dvswitch_cockpit/data/cache/gateway_history.json
sudo rm -f /var/www/html/dvswitch_cockpit/data/cache/runtime_state.json
```

Clear DMR callsign cache:

```bash
sudo rm -f /var/www/html/dvswitch_cockpit/data/cache/dmr_subscribers.json
```

Re-run setup:

```bash
cd /var/www/html/dvswitch_cockpit
sudo git pull origin main
sudo ./setup_dvswitch_cockpit.sh
```

---

## 📌 Important paths

```text
/var/www/html/dvswitch_cockpit
/var/www/html/dvswitch_cockpit/data/cache/
/var/www/html/dvswitch_cockpit/data/private/auth.ini
/etc/sudoers.d/dvswitch-cockpit-services
/etc/apache2/conf-available/dvswitch-cockpit-security.conf
```

---

## 📝 Notes

Cockpit reads information from AllTune2 or DVSwitch. It does not change your network settings, audio configuration or subscriber database.

## Network-Specific Audio Information

The audio panel follows the network you are using. For AllTune2 native networks, it shows the configured receive and transmit gains, vocoder, USRP ports and AGC setting. The gain bars show your configured settings, not live AGC measurements.

If you are using DVSwitch, the panel shows the Analog_Bridge audio information and mute status instead.

Cockpit does not change your audio settings. Make audio adjustments in the appropriate AllTune2 or DVSwitch configuration file.
