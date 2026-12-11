#!/usr/bin/env bash
set -Eeuo pipefail

APP_NAME="AllTune2 Cockpit"
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEST_DIR="${DEST_DIR:-/var/www/html/dvswitch_cockpit}"
SUDOERS_FILE="${SUDOERS_FILE:-/etc/sudoers.d/dvswitch-cockpit-services}"
CACHE_DIR="${CACHE_DIR:-$DEST_DIR/data/cache}"
PRIVATE_DIR="${PRIVATE_DIR:-$DEST_DIR/data/private}"
AUTH_CONFIG_FILE="${AUTH_CONFIG_FILE:-$PRIVATE_DIR/auth.ini}"
AUTH_CONFIG_EXAMPLE_FILE="${AUTH_CONFIG_EXAMPLE_FILE:-$PRIVATE_DIR/auth.ini.example}"
APACHE_CONF_FILE="${APACHE_CONF_FILE:-/etc/apache2/conf-available/dvswitch-cockpit-security.conf}"
WEB_USER="${WEB_USER:-www-data}"
WEB_GROUP="${WEB_GROUP:-www-data}"
AUTH_ACTION="normal"

case "${1:-}" in
  --set-admin-password|--auth)
    AUTH_ACTION="set-password"
    shift
    ;;
  --disable-auth)
    AUTH_ACTION="disable-auth"
    shift
    ;;
  --help|-h)
    echo "Usage:"
    echo "  sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh"
    echo "  sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --set-admin-password"
    echo "  sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --disable-auth"
    echo
    echo "Normal setup/update preserves existing auth settings."
    echo "--set-admin-password changes only the AllTune2 Cockpit web login password."
    echo "--disable-auth turns login off and keeps the saved hash."
    exit 0
    ;;
  "")
    ;;
  *)
    echo "[ERROR] Unknown option: ${1}" >&2
    echo "Run: sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --help" >&2
    exit 1
    ;;
esac

if [[ "$#" -gt 0 ]]; then
  echo "[ERROR] Too many arguments." >&2
  echo "Run: sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --help" >&2
  exit 1
fi

if [[ $EUID -ne 0 ]]; then
  echo "Please run as root: sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh" >&2
  exit 1
fi

# The documented installation is a Git checkout at the dashboard path.
# Refuse out-of-tree copying rather than deleting an existing installation.
if [[ "$SRC_DIR" != "$DEST_DIR" || "$DEST_DIR" != /var/www/html/dvswitch_cockpit ||
      "$CACHE_DIR" != "$DEST_DIR/data/cache" || "$PRIVATE_DIR" != "$DEST_DIR/data/private" ||
      "$AUTH_CONFIG_FILE" != "$PRIVATE_DIR/auth.ini" || "$AUTH_CONFIG_EXAMPLE_FILE" != "$PRIVATE_DIR/auth.ini.example" ||
      "$SUDOERS_FILE" != /etc/sudoers.d/dvswitch-cockpit-services ||
      "$APACHE_CONF_FILE" != /etc/apache2/conf-available/dvswitch-cockpit-security.conf ]]; then
  echo "[ERROR] Run setup from the installed /var/www/html/dvswitch_cockpit checkout; alternate copy paths are not supported." >&2
  exit 1
fi
umask 077
exec 9>/run/lock/dvswitch-cockpit-setup.lock
flock -n 9 || { echo "[ERROR] Another Cockpit setup is running." >&2; exit 1; }

ensure_auth_config_defaults() {
  [[ ! -L "$DEST_DIR/data" && ! -L "$PRIVATE_DIR" ]]
  mkdir -p "$PRIVATE_DIR"
  [[ ! -L "$AUTH_CONFIG_FILE" && ! -L "$AUTH_CONFIG_EXAMPLE_FILE" ]]
  for f in "$AUTH_CONFIG_FILE" "$AUTH_CONFIG_EXAMPLE_FILE"; do
    [[ ! -e "$f" || ( -f "$f" && $(stat -c %h "$f") == 1 ) ]]
  done
  chown root:"$WEB_GROUP" "$PRIVATE_DIR"
  chmod 0750 "$PRIVATE_DIR"

  if [[ ! -f "$AUTH_CONFIG_EXAMPLE_FILE" ]]; then
    cat > "$AUTH_CONFIG_EXAMPLE_FILE" <<'EOF_AUTH_EXAMPLE'
; DVSwitch Cockpit optional web login
; The real local file is data/private/auth.ini and must not be committed.

DVSWITCH_COCKPIT_AUTH_ENABLED=0
DVSWITCH_COCKPIT_ADMIN_USER="admin"
DVSWITCH_COCKPIT_ADMIN_PASSWORD_HASH=""
EOF_AUTH_EXAMPLE
  fi

  if [[ ! -f "$AUTH_CONFIG_FILE" ]]; then
    (umask 077; cp -- "$AUTH_CONFIG_EXAMPLE_FILE" "$AUTH_CONFIG_FILE")
  fi

  chown root:"$WEB_GROUP" "$PRIVATE_DIR"
  chmod 0750 "$PRIVATE_DIR"
  chown root:"$WEB_GROUP" "$AUTH_CONFIG_FILE"
  chmod 0640 "$AUTH_CONFIG_FILE"
  chown root:root "$AUTH_CONFIG_EXAMPLE_FILE"
  chmod 0644 "$AUTH_CONFIG_EXAMPLE_FILE"
}

auth_ini_get() {
  local key="$1"
  local default_value="${2:-}"

  /usr/bin/php -r '
    $path = $argv[1];
    $key = $argv[2];
    $default = $argv[3];
    $cfg = is_readable($path) ? parse_ini_file($path, false, INI_SCANNER_RAW) : [];
    $value = is_array($cfg) && array_key_exists($key, $cfg) ? (string)$cfg[$key] : $default;
    $value = trim($value);
    if (strlen($value) >= 2 && $value[0] === "\"" && substr($value, -1) === "\"") {
        $value = substr($value, 1, -1);
    }
    echo $value;
  ' "$AUTH_CONFIG_FILE" "$key" "$default_value"
}

write_auth_config() {
  local enabled="$1"
  local user="$2"
  local hash="$3"

  local staged
  staged="$(mktemp "$PRIVATE_DIR/.auth-XXXXXXXX")"
  chmod 0600 "$staged"
  cat > "$staged" <<EOF_AUTH_CONFIG
; DVSwitch Cockpit optional web login
; The real local file is data/private/auth.ini and must not be committed.

DVSWITCH_COCKPIT_AUTH_ENABLED=$enabled
DVSWITCH_COCKPIT_ADMIN_USER="$user"
DVSWITCH_COCKPIT_ADMIN_PASSWORD_HASH="$hash"
EOF_AUTH_CONFIG

  chown root:"$WEB_GROUP" "$staged"
  chmod 0640 "$staged"
  mv -fT -- "$staged" "$AUTH_CONFIG_FILE"
}

run_auth_password_setup() {
  ensure_auth_config_defaults

  echo
  echo "AllTune2 Cockpit Web Login Password Setup"
  echo "========================================="
  echo
  echo "This changes only the AllTune2 Cockpit web login password."
  echo "The password hash is created automatically."
  echo "The plain password is not stored."
  echo

  local password_one=""
  local password_two=""
  local current_user=""

  current_user="$(auth_ini_get DVSWITCH_COCKPIT_ADMIN_USER admin)"
  [[ "$current_user" != "" ]] || current_user="admin"

  read -r -s -p "New admin password: " password_one
  echo

  if [[ -z "$password_one" ]]; then
    echo "[ERROR] Password cannot be blank for --set-admin-password. Use --disable-auth to turn login off." >&2
    exit 1
  fi

  read -r -s -p "Confirm admin password: " password_two
  echo

  if [[ "$password_one" != "$password_two" ]]; then
    echo "[ERROR] Passwords did not match. No changes were made." >&2
    exit 1
  fi

  local hash=""
  hash="$(printf '%s' "$password_one" | /usr/bin/php -r '$password = stream_get_contents(STDIN); echo password_hash($password, PASSWORD_DEFAULT);')"

  if [[ -z "$hash" ]]; then
    echo "[ERROR] Failed to create password hash. No changes were made." >&2
    exit 1
  fi

  write_auth_config 1 "$current_user" "$hash"

  unset password_one password_two

  echo
  echo "[OK] Web login enabled."
  echo "[OK] Password hash saved to data/private/auth.ini."
  echo
  echo "Next steps:"
  echo "1. Open /dvswitch_cockpit/ in your browser."
  echo "2. Click Login."
  echo "3. Enter the password you just set."
  echo
  echo "Notes:"
  echo "- The plain password was not stored."
  echo "- Running sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh normally will not change this password."
  echo "- To disable login later, run: sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --disable-auth"
}

run_auth_disable() {
  ensure_auth_config_defaults

  local current_user=""
  local current_hash=""

  current_user="$(auth_ini_get DVSWITCH_COCKPIT_ADMIN_USER admin)"
  current_hash="$(auth_ini_get DVSWITCH_COCKPIT_ADMIN_PASSWORD_HASH "")"
  [[ "$current_user" != "" ]] || current_user="admin"

  write_auth_config 0 "$current_user" "$current_hash"

  echo
  echo "AllTune2 Cockpit Web Login Disable"
  echo "=================================="
  echo
  echo "[OK] Web login disabled."
  if [[ "$current_hash" != "" ]]; then
    echo "[OK] Existing password hash was kept."
  else
    echo "[OK] No password hash was set."
  fi
  echo
  echo "Next steps:"
  echo "1. Open /dvswitch_cockpit/ in your browser."
  echo "2. AllTune2 Cockpit should show No Login / Normal mode."
  echo
  echo "To re-enable login later:"
  echo "- Run sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --set-admin-password"
}

if [[ "$AUTH_ACTION" != normal ]] && runuser -u "$WEB_USER" -- test -w "$DEST_DIR/data"; then
  echo "[ERROR] Run normal setup first to protect application directories." >&2; exit 1
fi

if [[ "$AUTH_ACTION" == "set-password" ]]; then
  run_auth_password_setup
  exit 0
fi

if [[ "$AUTH_ACTION" == "disable-auth" ]]; then
  run_auth_disable
  exit 0
fi

echo "Please wait while AllTune2 Cockpit installs."

# Check payload before changing dependencies or system integration.
for f in index.php login.php logout.php .htaccess api/runtime_status.php api/security.php \
    api/service_action.php api/runtime/common.php api/runtime/history.php api/runtime/resolver.php \
    includes/system_ribbon.php static/app.css static/app.js static/theme.css static/theme.js VERSION; do
  [[ -f "$DEST_DIR/$f" && ! -L "$DEST_DIR/$f" ]] || { echo "[ERROR] Missing payload: $f" >&2; exit 1; }
done
for backend in Bmtd Tgifd Ipsc3d M17d P25d Nxdnd Ysfd Dstard BmStfu BmStock TgifHblink Ysf Dstar P25 Nxdn Generic; do
  f="api/runtime/adapters/${backend}Adapter.php"
  [[ -f "$DEST_DIR/$f" && ! -L "$DEST_DIR/$f" ]] || { echo "[ERROR] Missing adapter: $f" >&2; exit 1; }
done
[[ ! -L "$DEST_DIR/data" && ! -L "$CACHE_DIR" && ! -L "$PRIVATE_DIR" ]]

# No DVSwitch packages are required. Retain existing PHP-FPM if configured.
NEED_PKGS=()
for pair in apache2:apache2 php:php python3:python3 unzip:unzip sudo:sudo git:git pgrep:procps curl:curl; do
  command -v "${pair%%:*}" >/dev/null 2>&1 || NEED_PKGS+=("${pair#*:}")
done
if ((${#NEED_PKGS[@]})); then
  apt-get update 9>&-
  apt-get install -y "${NEED_PKGS[@]}" 9>&-
fi
if ! apache2ctl -M 2>/dev/null | grep -E 'php_module|proxy_fcgi_module' >/dev/null; then
  apt-get update 9>&-
  apt-get install -y libapache2-mod-php 9>&-
fi
apache2ctl -M 2>/dev/null | grep -E 'php_module|proxy_fcgi_module' >/dev/null
/usr/bin/php -r 'exit(PHP_VERSION_ID >= 80100 && extension_loaded("json") && extension_loaded("session") ? 0 : 1);'
getent passwd "$WEB_USER" >/dev/null
getent group "$WEB_GROUP" >/dev/null
while IFS= read -r -d '' f; do /usr/bin/php -l "$f" >/dev/null; done < <(find "$DEST_DIR/api" "$DEST_DIR/includes" -type f -name '*.php' -print0)
for f in index.php login.php logout.php; do /usr/bin/php -l "$DEST_DIR/$f" >/dev/null; done
apache2ctl configtest
visudo -c >/dev/null

# Protect source and Git metadata from the web process. Retain the owner's
# executable bits and existing non-web updater ownership; never rewrite Git modes.
/usr/bin/python3 - "$DEST_DIR" "$WEB_USER" "$WEB_GROUP" <<'PY_PERMS'
import os, stat, sys, pwd, grp
from pathlib import Path
root=Path(sys.argv[1]); web=pwd.getpwnam(sys.argv[2]).pw_uid; group=grp.getgrnam(sys.argv[3]).gr_gid
# Walk without following links, reject ambiguous paths before changing anything.
entries=[]
for parent, dirs, files in os.walk(root, followlinks=False):
    p=Path(parent)
    if p==root/'data':
        dirs[:]=[d for d in dirs if d not in ('cache','private')]
    for name in dirs+files:
        q=p/name; st=q.lstat()
        if stat.S_ISLNK(st.st_mode) or not (stat.S_ISDIR(st.st_mode) or stat.S_ISREG(st.st_mode)) or (stat.S_ISREG(st.st_mode) and st.st_nlink!=1):
            raise SystemExit(f'Unsafe source path: {q}')
    entries.append(p)
    entries.extend(p/f for f in files)
for p in entries:
    st=p.lstat(); mode=stat.S_IMODE(st.st_mode)
    if st.st_uid==web:
        os.chown(p,0,0 if st.st_gid==group else st.st_gid,follow_symlinks=False)
    # Do not change executable bits or widen private Git permissions.
    os.chmod(p,mode & ~0o022,follow_symlinks=False)
PY_PERMS
mkdir -p "$CACHE_DIR" "$PRIVATE_DIR"
chmod 0755 "$DEST_DIR/data"
# Private directory cannot be changed by the web process. Validate before using.
/usr/bin/python3 - "$PRIVATE_DIR" "$CACHE_DIR" <<'PY_SAFE_DATA'
import os, stat, sys
from pathlib import Path
for root in map(Path,sys.argv[1:]):
    for parent, dirs, files in os.walk(root,followlinks=False):
        for p in [Path(parent)]+[Path(parent)/n for n in dirs+files]:
            st=p.lstat()
            if not (stat.S_ISDIR(st.st_mode) or stat.S_ISREG(st.st_mode)) or (stat.S_ISREG(st.st_mode) and st.st_nlink!=1):
                raise SystemExit(f'Unsafe cache/private path: {p}')
PY_SAFE_DATA
ensure_auth_config_defaults
/usr/bin/php -r '$c=parse_ini_file($argv[1],false,INI_SCANNER_RAW); exit(is_array($c) ? 0 : 1);' "$AUTH_CONFIG_FILE"
# Cache is writable only by the web user; use descriptor-based operations
# when normalizing an existing cache to avoid following substituted links.
/usr/bin/python3 - "$CACHE_DIR" "$WEB_USER" "$WEB_GROUP" <<'PY_CACHE_PERMS'
import os,stat,sys,pwd,grp
uid=pwd.getpwnam(sys.argv[2]).pw_uid; gid=grp.getgrnam(sys.argv[3]).gr_gid
for parent,dirs,files,fd in os.fwalk(sys.argv[1],follow_symlinks=False):
    os.fchown(fd,uid,gid); os.fchmod(fd,0o750)
    for name in dirs:
        if not stat.S_ISDIR(os.stat(name,dir_fd=fd,follow_symlinks=False).st_mode): raise SystemExit('Unsafe cache directory')
    for name in files:
        try: f=os.open(name,os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK,dir_fd=fd)
        except FileNotFoundError: continue
        try:
            st=os.fstat(f)
            if not stat.S_ISREG(st.st_mode) or st.st_nlink!=1: raise SystemExit('Unsafe cache file')
            os.fchown(f,uid,gid); os.fchmod(f,0o640|(stat.S_IMODE(st.st_mode)&0o111))
        finally: os.close(f)
PY_CACHE_PERMS
# Import only absent cache records from trusted regular files. Never overwrite
# existing history, credentials, or newer data; never delete old /tmp records.
runuser -u "$WEB_USER" -- /usr/bin/python3 - "$CACHE_DIR" "$WEB_USER" "$WEB_GROUP" <<'PY_CACHE'
import os,stat,sys,pwd,grp,json,glob
from pathlib import Path
cache=Path(sys.argv[1]); uid=pwd.getpwnam(sys.argv[2]).pw_uid; gid=grp.getgrnam(sys.argv[3]).gr_gid
pairs=[('/tmp/dvswitch_cockpit_dmr_subscribers.json','dmr_subscribers.json'),('/tmp/dvswitch_cockpit_gateway_history.json','gateway_history.json'),('/tmp/dvcockpit_cpu_sample.json','dvcockpit_cpu_sample.json'),('/var/cache/dvswitch-cockpit/subscriber_ids.lastgood.csv','subscriber_ids.lastgood.csv')]
pairs += [(p,Path(p).name) for p in glob.glob('/tmp/dvcockpit_rate_*.json')]
if not Path('/tmp/dvswitch_cockpit_rate_limit').is_symlink():
    pairs += [(p,'rate_limit/'+Path(p).name) for p in glob.glob('/tmp/dvswitch_cockpit_rate_limit/*.json')]
for old,rel in pairs:
    dest=cache/rel
    if dest.exists(): continue
    try:
        fd=os.open(old,os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK)
    except OSError: continue
    with os.fdopen(fd,'rb') as f:
        st=os.fstat(f.fileno())
        if not stat.S_ISREG(st.st_mode) or st.st_uid not in (0,uid) or st.st_mode&0o022 or st.st_size>64*1024*1024: continue
        data=f.read(64*1024*1024+1)
    if not data or len(data)>64*1024*1024: continue
    if rel.endswith('.json'):
        try:
            if not isinstance(json.loads(data),(dict,list)): continue
        except (ValueError,UnicodeError): continue
    dest.parent.mkdir(parents=True,exist_ok=True)
    try: fd=os.open(dest,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o640)
    except FileExistsError: continue
    with os.fdopen(fd,'wb') as f: f.write(data)
PY_CACHE
for f in "$DEST_DIR" "$DEST_DIR/api" "$DEST_DIR/includes" "$DEST_DIR/static" "$PRIVATE_DIR"; do
  if runuser -u "$WEB_USER" -- test -w "$f"; then echo "[ERROR] Web user can write protected path: $f" >&2; exit 1; fi
done
while IFS= read -r -d '' f; do
  runuser -u "$WEB_USER" -- test -r "$f"
  if runuser -u "$WEB_USER" -- test -w "$f"; then echo "[ERROR] Web user can write application source: $f" >&2; exit 1; fi
done < <(find "$DEST_DIR/api" "$DEST_DIR/includes" "$DEST_DIR/static" -type f -print0)
for f in index.php login.php logout.php; do
  runuser -u "$WEB_USER" -- test -r "$DEST_DIR/$f"
  if runuser -u "$WEB_USER" -- test -w "$DEST_DIR/$f"; then echo "[ERROR] Web user can write $f" >&2; exit 1; fi
done
runuser -u "$WEB_USER" -- test -r "$AUTH_CONFIG_FILE"
runuser -u "$WEB_USER" -- test -w "$CACHE_DIR"
if runuser -u "$WEB_USER" -- test -w "$AUTH_CONFIG_FILE"; then echo "[ERROR] Web user can write auth config." >&2; exit 1; fi

# Capture existing integration before any sudoers/Apache changes. Keep a
# protected recovery script with exact original file and symlink metadata.
BROOT=/var/backups/dvswitch-cockpit
mkdir -p "$BROOT"
RECOVERY="$(mktemp -d "$BROOT/SETUP-XXXXXXXX")"
APACHE_POLLING_CONF_NAME=dvswitch-cockpit-polling
APACHE_POLLING_CONF_FILE=/etc/apache2/conf-available/dvswitch-cockpit-polling.conf
WAS_ACTIVE=0
if systemctl is-active --quiet apache2; then WAS_ACTIVE=1; fi
/usr/bin/python3 - "$RECOVERY" "$SUDOERS_FILE" "$APACHE_CONF_FILE" "$APACHE_POLLING_CONF_FILE" "$WAS_ACTIVE" <<'PY_SNAPSHOT'
import os,shutil,sys,json
from pathlib import Path
backup=Path(sys.argv[1]); paths=[Path(x) for x in sys.argv[2:5]]
paths += [Path('/etc/apache2/conf-enabled')/p.name for p in paths[1:3]]
bases=[Path('/etc/apache2/sites-available'),Path('/etc/apache2/sites-enabled')]
for base in bases:
    for p in base.glob('*.conf'):
        real=p.resolve()
        if real.is_file() and any(real.parent==b for b in bases) and real not in paths: paths.append(real)
manifest=[]
for i,p in enumerate(paths):
    present=os.path.lexists(p); name=str(i)
    if present:
        if p.is_symlink(): os.symlink(os.readlink(p),backup/name)
        elif p.is_file():
            shutil.copy2(p,backup/name); st=p.stat(); os.chown(backup/name,st.st_uid,st.st_gid)
        else: raise SystemExit(f'Unexpected integration path: {p}')
    manifest.append([str(p),name,present,os.readlink(p) if p.is_symlink() else None])
(backup/'integration.json').write_text(json.dumps(manifest))
(backup/'was-active').write_text(sys.argv[5])
PY_SNAPSHOT
cat > "$RECOVERY/rollback.sh" <<'ROLLBACK'
#!/bin/bash
set -euo pipefail
umask 077
cd "$(dirname "$0")"
sha256sum -c SHA256SUMS.txt --quiet
/usr/bin/python3 - <<'PY_RESTORE'
import json,os,shutil,tempfile
from pathlib import Path
for name,stored,present,link_target in json.loads(Path('integration.json').read_text()):
    p=Path(name); src=Path(stored)
    if not present:
        if os.path.lexists(p): p.unlink()
        continue
    if link_target is not None:
        if not src.is_symlink() or os.readlink(src)!=link_target: raise SystemExit("Recovery symlink mismatch")
        if p.is_symlink() and os.readlink(p)==os.readlink(src): continue
        if os.path.lexists(p): p.unlink()
        os.symlink(os.readlink(src),p)
    else:
        fd,tmp=tempfile.mkstemp(prefix='.cockpit-restore-',dir=p.parent); os.close(fd)
        try:
            shutil.copy2(src,tmp); st=src.stat(); os.chown(tmp,st.st_uid,st.st_gid); os.replace(tmp,p)
        finally:
            if os.path.exists(tmp): os.unlink(tmp)
PY_RESTORE
visudo -c >/dev/null
apache2ctl configtest
if [[ $(cat was-active) == 1 ]]; then systemctl reload apache2 9>&- || systemctl start apache2 9>&-; else systemctl stop apache2 9>&-; fi
echo "Original Cockpit integration restored. Backup retained: $PWD"
ROLLBACK
chmod 0700 "$RECOVERY/rollback.sh"
( cd "$RECOVERY"; find . -maxdepth 1 -type f ! -name SHA256SUMS.txt -print0 | sort -z | xargs -0 sha256sum > SHA256SUMS.txt; sha256sum -c SHA256SUMS.txt --quiet )
echo "Protected integration recovery: $RECOVERY/rollback.sh"
rollback_setup(){
  local rc=$?
  trap - ERR INT TERM
  for staged in "${SUDO_STAGE:-}" "${APACHE_STAGE:-}" "${POLL_STAGE:-}"; do
    [[ -z "$staged" ]] || rm -f -- "$staged"
  done
  echo "[ERROR] Setup failed; restoring prior sudoers and Apache integration." >&2
  /bin/bash "$RECOVERY/rollback.sh" || echo "[ERROR] Automatic recovery failed; retained: $RECOVERY" >&2
  exit "$rc"
}
trap rollback_setup ERR
trap 'false' INT TERM
echo
echo "[4/7] Installing sudoers rule..."
SUDO_STAGE="$(mktemp /etc/sudoers.d/.cockpit-XXXXXXXX)"
cat > "$SUDO_STAGE" <<EOF_SUDOERS
# Managed by setup_dvswitch_cockpit.sh
# Allows the DVSwitch Cockpit web UI to restart DVSwitch services
# and read AllStarLink node-link state for TGIF private audio detection.
$WEB_USER ALL=(root) NOPASSWD: /usr/bin/systemctl restart analog_bridge.service, /usr/bin/systemctl restart mmdvm_bridge.service, /usr/sbin/asterisk -rx rpt nodes *
EOF_SUDOERS

chown root:root "$SUDO_STAGE"
chmod 0440 "$SUDO_STAGE"
if ! visudo -cf "$SUDO_STAGE"; then rm -f "$SUDO_STAGE"; false; fi
mv -fT -- "$SUDO_STAGE" "$SUDOERS_FILE"
visudo -c >/dev/null
for svc in analog_bridge.service mmdvm_bridge.service; do
  sudo -l -U "$WEB_USER" /usr/bin/systemctl restart "$svc" >/dev/null
done
if [[ -x /usr/sbin/asterisk ]]; then sudo -l -U "$WEB_USER" /usr/sbin/asterisk -rx "rpt nodes 1" >/dev/null; fi

echo
echo "[5/7] Installing Apache access-control config if available..."
if [[ -d /etc/apache2/conf-available ]]; then
  APACHE_STAGE="$(mktemp /etc/apache2/conf-available/.cockpit-security-XXXXXXXX)"
  cat > "$APACHE_STAGE" <<EOF_APACHE
# Managed by setup_dvswitch_cockpit.sh
# DVSwitch Cockpit is intended for local/trusted network access only.
<Directory "$DEST_DIR">
    Options -Indexes
    AllowOverride All
    Require ip 127.0.0.1 ::1 10.0.0.0/8 172.16.0.0/12 192.168.0.0/16 169.254.0.0/16 100.64.0.0/10 fc00::/7 fe80::/10
    <FilesMatch "(^\.|~$|\.(bak|old|orig|tmp|swp|swo|log|zip|tar|tgz|gz|patch|b64|ini|cfg|yml|yaml|csv|sqlite|db|md|txt|sh)$)">
        Require all denied
    </FilesMatch>
    <FilesMatch "^(VERSION|tree\.txt|config\.ini|subscriber_ids\.csv|ABInfo_.*\.json)$">
        Require all denied
    </FilesMatch>
</Directory>

<DirectoryMatch "^$DEST_DIR/(\.git|\.github|docs|systemd|tools|templates|includes|api/runtime|data/cache|data/private)(/|$)">
    Require all denied
</DirectoryMatch>
EOF_APACHE
  chmod 0644 "$APACHE_STAGE"
  chown root:root "$APACHE_STAGE"
  mv -fT -- "$APACHE_STAGE" "$APACHE_CONF_FILE"
  a2enconf dvswitch-cockpit-security >/dev/null
else
  echo "[ERROR] Apache conf-available not found." >&2; false
fi

echo "Installing shared Apache polling filter..."
POLL_STAGE="$(mktemp /etc/apache2/conf-available/.cockpit-polling-XXXXXXXX)"
cat > "$POLL_STAGE" <<'EOF_APACHE_POLLING'
# Managed by setup_dvswitch_cockpit.sh
# Marks only DVSwitch Cockpit high-frequency polling requests for access-log suppression.
SetEnvIf Request_URI "^/dvswitch_cockpit/api/runtime_status\.php$" dontlog_app_polling=1
SetEnvIfExpr "%{REQUEST_URI} == '/dvswitch_cockpit/index.php' && %{QUERY_STRING} =~ m#(^|&)dvc_ribbon_ajax=1(&|$)#" dontlog_app_polling=1
EOF_APACHE_POLLING
chmod 0644 "$POLL_STAGE"
chown root:root "$POLL_STAGE"
mv -fT -- "$POLL_STAGE" "$APACHE_POLLING_CONF_FILE"
a2enconf "$APACHE_POLLING_CONF_NAME" >/dev/null
/usr/bin/python3 - <<'PYAPACHE'
import json
import pathlib
import re
import shutil
import sys

import os
import tempfile

generic_expr_line = 'CustomLog ${APACHE_LOG_DIR}/access.log combined "expr=!(reqenv(\'dontlog_app_polling\') == \'1\' || (reqenv(\'dontlog_app_polling_200\') == \'1\' && %{REQUEST_STATUS} == 200))"'

old_alltune_expr_line = 'CustomLog ${APACHE_LOG_DIR}/access.log combined "expr=!(%{REQUEST_URI} =~ m#^/alltune2/(api/status\\.php|public/alltune2_ribbon_bar\\.php)#)"'

old_alltune_cockpit_line = 'CustomLog ${APACHE_LOG_DIR}/access.log combined "expr=!((%{REQUEST_URI} =~ m#^/alltune2/(api/status\\.php|public/alltune2_ribbon_bar\\.php)#) || (%{REQUEST_URI} =~ m#^/dvswitch_cockpit/api/runtime_status\\.php#) || ((%{REQUEST_URI} =~ m#^/dvswitch_cockpit/index\\.php#) && (%{QUERY_STRING} =~ m#(^|&)dvc_ribbon_ajax=1(&|$)#)))"'

plain_customlog_re = re.compile(
    r'^(\s*)CustomLog\s+\$\{APACHE_LOG_DIR\}/access\.log\s+combined\s*$'
)

old_alltune_env_re = re.compile(
    r'^(\s*)CustomLog\s+\$\{APACHE_LOG_DIR\}/access\.log\s+combined\s+env=!dontlog_alltune2_polling\s*$'
)

alltune_marker_enabled = pathlib.Path(
    "/etc/apache2/conf-enabled/alltune2-polling.conf"
).exists()

paths = []
for base in (
    pathlib.Path("/etc/apache2/sites-available"),
    pathlib.Path("/etc/apache2/sites-enabled"),
):
    if not base.exists():
        continue

    for item in base.glob("*.conf"):
        try:
            real = item.resolve()
        except Exception:
            continue

        if real.exists() and real.is_file() and real.parent in (pathlib.Path("/etc/apache2/sites-available"), pathlib.Path("/etc/apache2/sites-enabled")) and real not in paths:
            paths.append(real)

changed = []
skipped = []

for path in paths:
    try:
        text = path.read_text()
    except Exception as exc:
        raise RuntimeError(f"Cannot read Apache site: {path}") from exc

    lines = text.splitlines(keepends=True)
    new_lines = []
    file_changed = False

    for line in lines:
        if "CustomLog" in line and "access.log" in line:
            raw = line.rstrip("\r\n")
            stripped = raw.strip()

            if stripped == generic_expr_line:
                new_lines.append(line)
                continue

            ending = "\n" if line.endswith("\n") else ""
            indent = raw[:len(raw) - len(raw.lstrip())]

            if stripped == old_alltune_expr_line:
                if alltune_marker_enabled:
                    new_lines.append(indent + generic_expr_line + ending)
                else:
                    # Preserve legacy AllTune2 filtering while also adding
                    # Cockpit filtering until AllTune2's new marker exists.
                    new_lines.append(indent + old_alltune_cockpit_line + ending)
                file_changed = True
                continue

            if stripped == old_alltune_cockpit_line:
                if alltune_marker_enabled:
                    new_lines.append(indent + generic_expr_line + ending)
                    file_changed = True
                else:
                    # This known legacy rule already protects both applications.
                    new_lines.append(line)
                continue

            old_env_match = old_alltune_env_re.match(raw)
            if old_env_match:
                if alltune_marker_enabled:
                    new_lines.append(
                        old_env_match.group(1) + generic_expr_line + ending
                    )
                else:
                    # Replace the known legacy AllTune2 env form with the known
                    # AllTune2+Cockpit expression so neither filter is lost.
                    new_lines.append(
                        old_env_match.group(1) + old_alltune_cockpit_line + ending
                    )
                file_changed = True
                continue

            plain_match = plain_customlog_re.match(raw)
            if plain_match:
                new_lines.append(
                    plain_match.group(1) + generic_expr_line + ending
                )
                file_changed = True
                continue

            if "expr=" in line or " env=" in line:
                skipped.append(
                    f"{path}: existing custom/combined CustomLog preserved"
                )
            else:
                skipped.append(
                    f"{path}: CustomLog access.log format not recognized; left unchanged"
                )

        new_lines.append(line)

    if not file_changed:
        continue

    fd, staged = tempfile.mkstemp(prefix=".cockpit-site-", dir=path.parent)
    try:
        with os.fdopen(fd, "w") as out: out.write("".join(new_lines))
        shutil.copystat(path, staged)
        st = path.stat(); os.chown(staged, st.st_uid, st.st_gid)
        os.replace(staged, path)
    finally:
        if os.path.exists(staged): os.unlink(staged)
    changed.append(str(path))

for item in skipped:
    print(f"SKIPPED {item}")

for item in changed:
    print(f"CHANGED {item}")

if not changed:
    print("NO_CHANGES")
PYAPACHE
apache2ctl configtest

echo
echo "[6/7] Reloading Apache if available..."
if [[ "$WAS_ACTIVE" == 1 ]]; then
  systemctl reload apache2 9>&-
else
  systemctl start apache2 9>&-
fi
for attempt in 1 2 3 4 5; do
  if systemctl is-active --quiet apache2; then break; fi
  sleep 1
done
systemctl is-active --quiet apache2
trap - ERR INT TERM
# Rebuild display-only state after successful activation; history and auth stay intact.
runuser -u "$WEB_USER" -- rm -f -- "$CACHE_DIR/runtime_state.json"
echo
echo "[7/7] Setup summary"
echo "Install path: $DEST_DIR"
echo "Sudoers:     $SUDOERS_FILE"
echo "Cache dir:   $CACHE_DIR"
echo "Auth config: $AUTH_CONFIG_FILE"
echo "Apache conf: $APACHE_CONF_FILE"
echo
echo "Open:"
echo "  http://<node-ip>/dvswitch_cockpit/"
echo
echo "Notes:"
echo "  - Cockpit reads runtime state only."
echo "  - It does not perform BM/TGIF/YSF connect or disconnect actions."
echo "  - Restart buttons are limited to Analog_Bridge and MMDVM_Bridge."
echo "  - DMR callsign lookup uses the existing DVSwitch subscriber database when available."
echo "  - Optional web login config is created disabled by default."
echo "  - Normal setup/update preserves existing web login settings."
echo "  - To set/change the web login password, run: sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --set-admin-password"
echo "  - To disable web login and keep the saved hash, run: sudo /var/www/html/dvswitch_cockpit/setup_dvswitch_cockpit.sh --disable-auth"
echo "  - A last-known-good subscriber fallback is kept in $CACHE_DIR when possible."
echo

echo "AllTune2 Cockpit installation completed successfully."
