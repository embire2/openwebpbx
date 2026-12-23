#!/bin/bash
# Operator-only add-on for the instance that owns the BizVoIP contract.
set -euo pipefail
[[ $EUID == 0 ]]
cd "$(dirname "$0")/../.."
dest=/opt/openwebpbx/porta-primary
install -d -o root -g root -m 0700 "$dest"
for file in resources/classes/{pbx_porta,pbx_porta_primary}.php packaging/debian/porta-primary-worker.php; do
    php -l "$file" >/dev/null
    install -o root -g root -m 0600 "$file" "$dest/$(basename "$file").new"
    mv -f -- "$dest/$(basename "$file").new" "$dest/$(basename "$file")"
done
/usr/bin/php "$dest/porta-primary-worker.php" --status
install -o root -g root -m 0644 packaging/debian/openwebpbx-porta-primary.cron /etc/cron.d/openwebpbx-porta-primary
