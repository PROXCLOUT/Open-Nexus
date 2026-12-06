#!/usr/bin/dash
# opennexus ssh gateway (ADR-0023): ForceCommand of every login in p-ssh.
# usage (fixed by nexusd in sshd_config): ssh-forward <shell|sftp> <cell-ip> <root>
# It opens a NEW ssh connection to the sshd of the customer's cell as the user "project" with the gateway key.
# Shell, commands, SFTP and SCP run in the cell, never in p-ssh. Nothing from the client is interpreted here:
# the client's command is handed over as ONE quoted argument to the remote side.
set -eu
mode=$1
ip=$2
root=$3
lib=/var/lib/opennexus/ssh
orig=${SSH_ORIGINAL_COMMAND-}

case $mode in shell | sftp) ;; *) exit 2 ;; esac

ssh_cell() {
	exec /usr/bin/ssh -F /dev/null -i "$lib/gateway_key" -o IdentitiesOnly=yes -o BatchMode=yes \
		-o StrictHostKeyChecking=yes -o UserKnownHostsFile="$lib/known_hosts" -o GlobalKnownHostsFile=/dev/null \
		-o ClearAllForwardings=yes -o ForwardAgent=no -o ForwardX11=no -o EscapeChar=none -o LogLevel=ERROR \
		-o KexAlgorithms=mlkem768x25519-sha256,sntrup761x25519-sha512,sntrup761x25519-sha512@openssh.com \
		-o Ciphers=chacha20-poly1305@openssh.com,aes256-gcm@openssh.com -o PasswordAuthentication=no -o ConnectTimeout=10 -o ServerAliveInterval=30 -o ServerAliveCountMax=3 "$@"
}

case $orig in
internal-sftp | */sftp-server)
	ssh_cell -T "project@$ip" "cd '$root' && exec /usr/lib/openssh/sftp-server"
	;;
esac

if [ "$mode" != shell ]; then
	echo "Dieses Konto darf nur SFTP nutzen." >&2
	exit 1
fi
if [ -z "$orig" ]; then
	if [ -t 0 ]; then
		ssh_cell -tt "project@$ip" "exec bash -l"
	fi
	ssh_cell -T "project@$ip" "exec bash -l"
fi
ssh_cell -T "project@$ip" "$orig"
