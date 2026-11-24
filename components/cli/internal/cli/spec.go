package cli

import (
	"fmt"
	"sort"
	"strings"
)

// opRef names one API operation of contracts/openapi.yaml.
type opRef struct{ ID, Method, Path string }

// cmdSpec is one row of the command table. Name is "group sub" as typed on
// the command line, Ops the contract operations the command calls. The table
// drives shell completion and the contract check test (spec_test.go): a command
// whose operation was renamed or dropped in the contract fails the test.
type cmdSpec struct {
	Name string
	Ops  []opRef
}

func o(id, method, path string) opRef { return opRef{id, method, path} }

var (
	opReauth  = o("reauth", "POST", "/auth/reauth")
	opJob     = o("getJob", "GET", "/jobs/{jobId}")
	opListSub = o("listSubscriptions", "GET", "/subscriptions")
	opListPrj = o("listProjects", "GET", "/projects")
	opListEnv = o("listEnvironments", "GET", "/projects/{projectId}/environments")
	opListSvc = o("listServices", "GET", "/services")
	opListDom = o("listDomains", "GET", "/domains")
	opListBak = o("listBackups", "GET", "/backups")
)

// commandTable lists every command with its operations. Commands that start a
// job also wait for it with getJob (opJob); sensitive ones may call reauth.
var commandTable = []cmdSpec{
	{"login", []opRef{o("login", "POST", "/auth/login"), o("verifyMfa", "POST", "/auth/mfa/verify"), o("getMe", "GET", "/me")}},
	{"logout", []opRef{o("logout", "POST", "/auth/logout")}},
	{"whoami", []opRef{o("getMe", "GET", "/me")}},
	{"status", []opRef{o("getHealth", "GET", "/health"), o("getOverview", "GET", "/overview")}},
	{"tokens list", []opRef{o("listApiTokens", "GET", "/me/tokens")}},
	{"tokens create", []opRef{o("createApiToken", "POST", "/me/tokens"), opReauth, opListSub, opListPrj}},
	{"tokens revoke", []opRef{o("revokeApiToken", "DELETE", "/me/tokens/{tokenId}"), opReauth}},

	{"customers list", []opRef{o("listCustomers", "GET", "/customers")}},
	{"customers show", []opRef{o("getCustomer", "GET", "/customers/{customerId}")}},
	{"customers create", []opRef{o("createCustomer", "POST", "/customers")}},
	{"customers delete", []opRef{o("deleteCustomer", "DELETE", "/customers/{customerId}"), opReauth, opJob}},

	{"subscriptions list", []opRef{opListSub}},
	{"subscriptions show", []opRef{o("getSubscription", "GET", "/subscriptions/{subscriptionId}")}},
	{"subscriptions create", []opRef{o("createSubscription", "POST", "/subscriptions"), o("listPlans", "GET", "/plans"), opJob}},
	{"subscriptions delete", []opRef{o("deleteSubscription", "DELETE", "/subscriptions/{subscriptionId}"), opReauth, opJob}},

	{"projects list", []opRef{opListPrj}},
	{"projects show", []opRef{o("getProject", "GET", "/projects/{projectId}")}},
	{"projects create", []opRef{o("createProject", "POST", "/subscriptions/{subscriptionId}/projects"), opJob}},
	{"projects delete", []opRef{o("deleteProject", "DELETE", "/projects/{projectId}"), opReauth, opJob}},
	{"projects purge", []opRef{o("purgeProject", "POST", "/projects/{projectId}/purge")}},

	{"envs list", []opRef{opListEnv}},
	{"envs show", []opRef{o("getEnvironment", "GET", "/environments/{environmentId}")}},
	{"envs clone", []opRef{o("createEnvironment", "POST", "/projects/{projectId}/environments"), opJob}},
	{"envs promote", []opRef{o("promoteEnvironment", "POST", "/environments/{environmentId}/promote"), opJob}},
	{"envs delete", []opRef{o("deleteEnvironment", "DELETE", "/environments/{environmentId}"), opReauth, opJob}},
	{"envs purge", []opRef{o("purgeEnvironment", "POST", "/environments/{environmentId}/purge")}},

	{"services list", []opRef{opListSvc}},
	{"services show", []opRef{o("getService", "GET", "/services/{serviceId}")}},
	{"services create", []opRef{o("createService", "POST", "/environments/{environmentId}/services"), opJob}},
	{"services deploy", []opRef{o("createDeployment", "POST", "/services/{serviceId}/deployments"), opJob}},
	{"services rollback", []opRef{o("rollbackService", "POST", "/services/{serviceId}/rollback"), o("listDeployments", "GET", "/services/{serviceId}/deployments"), opJob}},
	{"services logs", []opRef{o("getServiceLogs", "GET", "/services/{serviceId}/logs")}},
	{"services start", []opRef{o("startService", "POST", "/services/{serviceId}/start"), opJob}},
	{"services stop", []opRef{o("stopService", "POST", "/services/{serviceId}/stop"), opJob}},
	{"services restart", []opRef{o("restartService", "POST", "/services/{serviceId}/restart"), opJob}},
	{"services delete", []opRef{o("deleteService", "DELETE", "/services/{serviceId}"), opReauth, opJob}},
	{"services env get", []opRef{o("listServiceEnv", "GET", "/services/{serviceId}/env")}},
	{"services env set", []opRef{o("patchServiceEnv", "PATCH", "/services/{serviceId}/env")}},
	{"services env unset", []opRef{o("patchServiceEnv", "PATCH", "/services/{serviceId}/env")}},
	{"deploy", []opRef{o("createDeployment", "POST", "/services/{serviceId}/deployments"), opJob}},
	{"logs", []opRef{o("getServiceLogs", "GET", "/services/{serviceId}/logs")}},

	{"domains list", []opRef{opListDom}},
	{"domains show", []opRef{o("getDomain", "GET", "/domains/{domainId}")}},
	{"domains add", []opRef{o("createDomain", "POST", "/environments/{environmentId}/domains")}},
	{"domains verify", []opRef{o("verifyDomain", "POST", "/domains/{domainId}/verify"), opJob}},
	{"domains rename", []opRef{o("renameDomain", "POST", "/domains/{domainId}/rename"), opJob}},
	{"domains temp", []opRef{o("issueTemporaryAddress", "POST", "/services/{serviceId}/temporary-addresses")}},
	{"domains remove", []opRef{o("deleteDomain", "DELETE", "/domains/{domainId}"), opReauth, opJob}},

	{"dns zones", []opRef{o("listDnsZones", "GET", "/dns/zones")}},
	{"dns records list", []opRef{o("listDnsRecords", "GET", "/dns/zones/{zoneId}/records")}},
	{"dns records add", []opRef{o("createDnsRecord", "POST", "/dns/zones/{zoneId}/records")}},
	{"dns records delete", []opRef{o("deleteDnsRecord", "DELETE", "/dns/zones/{zoneId}/records/{recordId}"), opJob}},

	{"backups list", []opRef{opListBak}},
	{"backups create", []opRef{o("createBackup", "POST", "/environments/{environmentId}/backups"), opJob}},
	{"backups restore", []opRef{o("restoreBackup", "POST", "/backups/{backupId}/restore"), opJob}},
	{"backups delete", []opRef{o("deleteBackup", "DELETE", "/backups/{backupId}")}},
	{"backups targets", []opRef{o("listBackupTargets", "GET", "/system/backup-targets")}},
	{"backups policies list", []opRef{o("listBackupPolicies", "GET", "/backup-policies")}},
	{"backups policies create", []opRef{o("createBackupPolicy", "POST", "/backup-policies"), o("listAvailableBackupTargets", "GET", "/backup-policies/available-targets")}},
	{"backups policies run", []opRef{o("runBackupPolicy", "POST", "/backup-policies/{backupPolicyId}/run"), opJob}},
	{"backups policies delete", []opRef{o("deleteBackupPolicy", "DELETE", "/backup-policies/{backupPolicyId}"), opJob}},

	{"cron list", []opRef{o("listCronJobs", "GET", "/environments/{environmentId}/cron-jobs")}},
	{"cron add", []opRef{o("createCronJob", "POST", "/environments/{environmentId}/cron-jobs")}},
	{"cron run", []opRef{o("runCronJob", "POST", "/environments/{environmentId}/cron-jobs/{cronJobId}/run")}},
	{"cron delete", []opRef{o("deleteCronJob", "DELETE", "/environments/{environmentId}/cron-jobs/{cronJobId}")}},

	{"ssh list", []opRef{o("listSshUsers", "GET", "/environments/{environmentId}/ssh-users")}},
	{"ssh add", []opRef{o("createSshUser", "POST", "/environments/{environmentId}/ssh-users"), opReauth}},
	{"ssh delete", []opRef{o("deleteSshUser", "DELETE", "/environments/{environmentId}/ssh-users/{sshUserId}"), opJob}},

	{"php show", []opRef{o("getServicePhp", "GET", "/services/{serviceId}/php")}},
	{"php set", []opRef{o("updateServicePhp", "PUT", "/services/{serviceId}/php"), opJob}},

	{"store list", []opRef{o("listStore", "GET", "/store")}},
	{"store show", []opRef{o("getStoreItem", "GET", "/store/{storeItemId}")}},
	{"store install", []opRef{o("installExtension", "POST", "/projects/{projectId}/extensions"), o("createService", "POST", "/environments/{environmentId}/services"), opJob}},

	{"settings get", []opRef{o("getSystemSettings", "GET", "/system/settings"), o("getSystemSettingsSection", "GET", "/system/settings/{section}")}},
	{"settings set", []opRef{o("updateSystemSettingsSection", "PATCH", "/system/settings/{section}"), opReauth}},

	{"jobs list", []opRef{o("listJobs", "GET", "/jobs")}},
	{"jobs show", []opRef{opJob}},
	{"jobs wait", []opRef{opJob}},
	{"notifications list", []opRef{o("listNotifications", "GET", "/notifications")}},
	{"notifications read", []opRef{o("markNotificationRead", "POST", "/notifications/{notificationId}/read")}},
	{"notifications read-all", []opRef{o("markAllNotificationsRead", "POST", "/notifications/read-all")}},

	{"system nodes", []opRef{o("listNodes", "GET", "/system/nodes")}},
	{"system cells", []opRef{o("listCells", "GET", "/system/cells")}},
	{"system updates", []opRef{o("getUpdateStatus", "GET", "/system/updates")}},
	{"system updates check", []opRef{o("checkUpdates", "POST", "/system/updates/check")}},
	{"system updates channel", []opRef{o("setUpdateChannel", "PUT", "/system/updates/channel")}},
	{"system updates apply", []opRef{o("applyUpdate", "POST", "/system/updates/apply"), opJob}},
	{"system updates postpone", []opRef{o("postponeUpdates", "POST", "/system/updates/postpone"), o("cancelUpdatePostponement", "DELETE", "/system/updates/postpone")}},
	{"audit", []opRef{o("listAudit", "GET", "/system/audit")}},

	{"docs", nil},
	{"completion", nil},
	{"version", nil},
}

// globalFlags are accepted by every command (completion offers them).
var globalFlags = []string{
	"--json", "--quiet", "--yes", "--lang", "--verbose", "--server", "--subscription", "--project", "--env",
	"--no-wait", "--reauth", "--password-stdin", "--q", "--sort", "--page", "--per-page",
}

// completionTree turns the command table into group -> sorted subcommands
// (multi-word names like "services env get" count their first two words).
func completionTree() (groups []string, subs map[string][]string) {
	set := map[string]map[string]bool{}
	for _, c := range commandTable {
		w := strings.Fields(c.Name)
		if set[w[0]] == nil {
			set[w[0]] = map[string]bool{}
		}
		if len(w) > 1 {
			set[w[0]][w[1]] = true
		}
	}
	subs = map[string][]string{}
	for g, m := range set {
		groups = append(groups, g)
		for s := range m {
			subs[g] = append(subs[g], s)
		}
		sort.Strings(subs[g])
	}
	// aliases that exist as commands but are not extra table rows
	groups = append(groups, "environments", "help")
	sort.Strings(groups)
	return groups, subs
}

func cmdCompletion(a *App, args []string) error {
	fs, g := a.newFlags("completion")
	pos, err := a.parse(fs, g, args)
	if err != nil {
		return err
	}
	if err := a.need(pos, 1, 1, "completion bash|zsh"); err != nil {
		return err
	}
	groups, subs := completionTree()
	switch pos[0] {
	case "bash":
		fmt.Fprint(a.Stdout, bashCompletion(groups, subs))
	case "zsh":
		fmt.Fprint(a.Stdout, zshCompletion(groups, subs))
	default:
		return usageErr("usage: nexus completion bash|zsh")
	}
	return nil
}

func bashCompletion(groups []string, subs map[string][]string) string {
	var b strings.Builder
	b.WriteString("# bash completion for nexus (generated: nexus completion bash)\n")
	b.WriteString("_nexus() {\n  local cur=\"${COMP_WORDS[COMP_CWORD]}\" group=\"${COMP_WORDS[1]}\"\n")
	b.WriteString("  if [ \"$COMP_CWORD\" -eq 1 ]; then\n    COMPREPLY=( $(compgen -W \"" + strings.Join(groups, " ") + "\" -- \"$cur\") )\n    return\n  fi\n")
	b.WriteString("  if [[ \"$cur\" == -* ]]; then\n    COMPREPLY=( $(compgen -W \"" + strings.Join(globalFlags, " ") + "\" -- \"$cur\") )\n    return\n  fi\n")
	b.WriteString("  if [ \"$COMP_CWORD\" -eq 2 ]; then\n    case \"$group\" in\n")
	for _, g := range groups {
		if len(subs[g]) > 0 {
			b.WriteString("      " + g + ") COMPREPLY=( $(compgen -W \"" + strings.Join(subs[g], " ") + "\" -- \"$cur\") ) ;;\n")
		}
	}
	b.WriteString("      completion) COMPREPLY=( $(compgen -W \"bash zsh\" -- \"$cur\") ) ;;\n    esac\n  fi\n}\ncomplete -F _nexus nexus\n")
	return b.String()
}

func zshCompletion(groups []string, subs map[string][]string) string {
	var b strings.Builder
	b.WriteString("#compdef nexus\n# zsh completion for nexus (generated: nexus completion zsh)\n")
	b.WriteString("_nexus() {\n  local -a groups flags\n  groups=(" + strings.Join(groups, " ") + ")\n")
	b.WriteString("  flags=(" + strings.Join(globalFlags, " ") + ")\n")
	b.WriteString("  if (( CURRENT == 2 )); then\n    _describe 'command' groups\n    return\n  fi\n")
	b.WriteString("  if [[ \"$words[CURRENT]\" == -* ]]; then\n    compadd -- $flags\n    return\n  fi\n")
	b.WriteString("  if (( CURRENT == 3 )); then\n    case \"$words[2]\" in\n")
	for _, g := range groups {
		if len(subs[g]) > 0 {
			b.WriteString("      " + g + ") compadd -- " + strings.Join(subs[g], " ") + " ;;\n")
		}
	}
	b.WriteString("      completion) compadd -- bash zsh ;;\n    esac\n  fi\n}\n_nexus \"$@\"\n")
	return b.String()
}
