#!/usr/bin/env bash
# The admin site and the mobile API are deployed separately but share a few
# PHP files. Each pair below must stay identical. Run from anywhere:
#     bash tools/check_shared_files.sh
set -u
cd "$(dirname "$0")/.."
status=0
for pair in \
  "CITISENSE/admin/partial/rewards_core.php citisense-mobile/api/rewards_core.php" \
  "CITISENSE/admin/partial/media_import_core.php citisense-mobile/api/media_import_core.php"; do
  set -- $pair
  if cmp -s "$1" "$2"; then
    echo "OK        $1 = $2"
  else
    echo "DIFFERENT $1 <> $2 (copy the changed one over the other)"
    status=1
  fi
done
exit $status
