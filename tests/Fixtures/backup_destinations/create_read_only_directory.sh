#!/bin/sh
# Test only, run by the sftp container at startup: a directory the tester user can list but cannot write into, holding a file it cannot delete.
set -e

readOnlyDirectory=/home/tester/read-only

mkdir -p "$readOnlyDirectory"
echo 'kept by the server' > "$readOnlyDirectory/undeletable.txt"
chown -R root:root "$readOnlyDirectory"
chmod 755 "$readOnlyDirectory"
chmod 644 "$readOnlyDirectory/undeletable.txt"
