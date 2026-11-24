package ops

import (
	"fmt"
	"strings"
)

// SSHLoginLocalUser maps customer login user@slug to the gateway unix account
// clients authenticate as (OpenSSH has no @ in usernames).
func SSHLoginLocalUser(login string) string {
	return strings.NewReplacer("@", "_at_", "/", "_").Replace(login)
}

// SSHUserAuthDir is the per-login state directory under the gateway lib path.
func SSHUserAuthDir(lib, login string) string {
	return lib + "/users/" + SSHLoginLocalUser(login)
}

// SSHGatewayChrootPath is the bind-mounted project/service root for SFTP chroot
// on p-ssh (cell filesystem projected under chroots/).
func SSHGatewayChrootPath(chroots, cell, filesRoot string) string {
	return chroots + "/" + cell + strings.TrimPrefix(filesRoot, "/")
}

// ProjectFilesRoot returns the service-relative root inside a cell (files.*).
func ProjectFilesRoot(service *string, serviceKind string) string {
	const projectRoot = "/srv/project"
	if service == nil {
		return projectRoot
	}
	if serviceKind == "website" {
		return projectRoot + "/www"
	}
	return projectRoot + "/.releases/" + *service + "/current"
}

// SSHGatewayUserMatch builds an sshd_config.d fragment for one login.
//
// Architecture: the gateway authenticates against local user deploy_at_myshop
// (login deploy@myshop). Match User ties that account to cell routing — SFTP
// uses internal-sftp + ChrootDirectory on the cell bind mount; shell logins
// run /usr/lib/opennexus/cell-shell (fixed argv into target cell as uid project,
// same confinement model as store.script / terminal.open).
func SSHGatewayUserMatch(a SSHUserSetArgs, lib, chroot string) string {
	local := SSHLoginLocalUser(a.Login)
	authDir := SSHUserAuthDir(lib, a.Login)
	var sb strings.Builder
	fmt.Fprintf(&sb, "# login %q → cell %q\n", a.Login, a.Cell)
	fmt.Fprintf(&sb, "Match User %q\n", local)
	fmt.Fprintf(&sb, "  AuthorizedKeysFile %q\n", authDir+"/authorized_keys")
	if !a.Enabled {
		sb.WriteString("  ForceCommand /bin/false\n")
		return sb.String()
	}
	if a.Shell {
		sb.WriteString("  # shell: cell entry as project uid (terminal.open semantics)\n")
		fmt.Fprintf(&sb, "  ForceCommand /usr/lib/opennexus/cell-shell %q", a.Cell)
		if a.Service != nil {
			fmt.Fprintf(&sb, " %q", *a.Service)
		}
		sb.WriteByte('\n')
	} else {
		sb.WriteString("  ForceCommand internal-sftp\n")
		fmt.Fprintf(&sb, "  ChrootDirectory %q\n", chroot)
	}
	return sb.String()
}

// FormatAuthorizedKeys joins validated public key lines for authorized_keys.
func FormatAuthorizedKeys(lines []string) string {
	if len(lines) == 0 {
		return ""
	}
	var sb strings.Builder
	for _, ln := range lines {
		fmt.Fprintf(&sb, "%s\n", strings.TrimSpace(ln))
	}
	return sb.String()
}
