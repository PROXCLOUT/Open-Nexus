# OpenNexus store script runner (ADR-0018, store.script.start). Fixed text, never built from input: nexusd starts it
# detached (setsid) in the cell as the unprivileged project user. Arguments: run directory, seconds, interpreter, script path.
# It writes pid, stdout, stderr and, last and atomically, exit ("<code> <end in ms>"); a run without exit and without a
# process is reported as lost.
exec >/dev/null 2>&1 </dev/null
d=$1
t=$2
interp=$3
p=$4
echo "$$" >"$d/pid.tmp" && mv "$d/pid.tmp" "$d/pid"
/usr/bin/timeout -k 10 "$t" "$interp" -eu "$p" >"$d/stdout" 2>"$d/stderr" </dev/null
rc=$?
echo "$rc $(/usr/bin/date +%s%3N)" >"$d/exit.tmp" && mv "$d/exit.tmp" "$d/exit"
