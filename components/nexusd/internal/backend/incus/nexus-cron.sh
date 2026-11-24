#!/bin/sh
# nexus-cron <id> <timeoutSeconds> <timezone> -- <command>
#
# Written by nexusd (cron.set) to /usr/local/bin/nexus-cron INSIDE a cell (root-owned, 0755). The cron daemon of the
# cell starts it as the unprivileged user "project"; cron.run starts it with the same arguments. nexusd never runs
# the command itself and never on the host. The wrapper sets the time zone, changes into the working directory of
# the job (written by nexusd to /etc/nexus-cron/cwd.d/<id>), enforces the timeout (exit status 124) and runs the
# command line once with the cell's own shell.
set -u
[ "$#" -eq 5 ] && [ "$4" = "--" ] || exit 2
id=$1
limit=$2
zone=$3
command=$5
case "$id" in "" | *[!A-Za-z0-9]*) exit 2 ;; esac
case "$limit" in "" | *[!0-9]*) exit 2 ;; esac
case "$zone" in "" | *[!A-Za-z0-9_+/-]*) exit 2 ;; esac
TZ=$zone
export TZ
dir=/srv/project
if [ -r "/etc/nexus-cron/cwd.d/$id" ]; then
	dir=$(cat "/etc/nexus-cron/cwd.d/$id")
fi
cd "$dir" 2>/dev/null || cd /srv/project || exit 2
exec /usr/bin/timeout -k 10 "$limit" /bin/sh -c "$command"
