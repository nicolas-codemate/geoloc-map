#!/bin/sh
# Test only, run by the sftp container at startup: a directory the tester user can list but cannot write into, holding files it cannot delete.
set -e

readOnlyDirectory=/home/tester/read-only

mkdir -p "$readOnlyDirectory"
echo 'kept by the server' > "$readOnlyDirectory/undeletable.txt"
# Three snapshot names, so a retention of 2 asks to delete the oldest one.
for day in 01 02 03; do
    echo 'snapshot kept by the server' > "$readOnlyDirectory/202001${day}T030000.000000Z-scheduled-1maps.json.enc"
done
chown -R root:root "$readOnlyDirectory"
chmod 755 "$readOnlyDirectory"
chmod 644 "$readOnlyDirectory"/*
