package ops

import "testing"

func TestWpCheckAllowsOnlyTheListedCalls(t *testing.T) {
	ok := [][]string{
		WpRead("core", "version"),
		WpRead("core", "check-update", "--format=json"),
		WpWrite("core", "update", "--version=6.7.1"),
		WpWrite("core", "update-db"),
		WpRead("plugin", "list", "--fields=name,status,version,update,update_version", "--format=json"),
		WpWrite("plugin", "update", "akismet", "woocommerce"),
		WpWrite("plugin", "update", "--all"),
		WpWrite("plugin", "deactivate", "akismet"),
		WpWrite("theme", "update", "twentytwentyfour"),
		WpRead("option", "get", "siteurl"),
		WpRead("config", "get", "WP_DEBUG"),
		WpWrite("config", "set", "DISALLOW_FILE_EDIT", "true", "--raw"),
		WpRead("user", "list", "--role=administrator", "--field=user_login", "--format=json"),
		WpRead("user", "list", "--fields=ID,user_login,roles", "--format=json"),
		WpWrite("user", "reset-password", "site admin", "--skip-email", "--porcelain"),
		WpWrite("maintenance-mode", "activate"),
		WpWrite("cache", "flush"),
		WpWrite("search-replace", "http://a.example.com", "https://b.example.com", "--skip-columns=guid", "--precise", "--report-changed-only", "--dry-run", "--all-tables-with-prefix"),
		WpRead("core", "verify-checksums"),
		WpRead("plugin", "verify-checksums", "--all"),
		WpWrite("option", "update", "blog_public", "0"), // wp.clone
	}
	for _, a := range ok {
		if !WpCheck(a) {
			t.Errorf("must be allowed: %q", a)
		}
	}
	bad := [][]string{
		{},
		WpWrite("option", "update", "blog_public", "1"), // only the closing direction
		WpWrite("option", "update", "siteurl", "http://evil.example"),
		WpWrite("option", "update", "blog_public"),
		WpWrite("option", "update", "blog_public", "0", "extra"),
		WpWrite("option", "delete", "blog_public"),
		{"eval", "system('id');"},
		{"eval-file", "x.php"},
		{"shell"},
		{"db", "query", "DROP TABLE wp_users"},
		{"db", "export"},
		{"package", "install", "x"},
		{"plugin", "install", "https://evil.example/x.zip"},
		{"plugin", "install", "akismet"},
		{"theme", "install", "https://evil.example/x.zip"},
		{"core", "download"},
		{"core", "update", "--version=6.7.1; id"},
		{"core", "version", "--exec=system('id');"},
		{"--exec=system('id');", "core", "version"},
		{"--require=/tmp/x.php", "core", "version"},
		{"--ssh=host", "core", "version"},
		{"--url=http://x", "core", "version"},
		{"option", "get", "admin_email"},
		{"option", "update", "siteurl", "http://x"},
		{"config", "get", "DB_PASSWORD"},
		{"config", "set", "DB_PASSWORD", "x", "--raw"},
		{"config", "set", "WP_DEBUG", "1+1", "--raw"},
		{"user", "list", "--fields=user_pass"},
		{"user", "list", "--fields=ID,user_pass"},
		{"user", "create", "x", "x@example.com", "--role=administrator"},
		{"user", "update", "1", "--user_pass=x"},
		{"user", "reset-password", "-x", "--skip-email"},
		{"plugin", "update", "../../x"},
		{"plugin", "update", "-all"},
		{"plugin", "activate", "a", "b"},
		{"search-replace", "-x", "y"},
		{"search-replace", "a", "--regex"},
		{"search-replace", "a b", "c"},
		{"search-replace", "a", "b", "--export=/tmp/x.sql"},
		{"cache", "flush", "--x"},
		{"maintenance-mode", "activate", "--x"},
	}
	for _, a := range bad {
		if WpCheck(a) {
			t.Errorf("must be refused: %q", a)
		}
	}
}

func TestWpArgumentsAreValidated(t *testing.T) {
	base := `"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www"`
	decodeOK(t, "wp.maintenance", `{`+base+`,"enabled":true}`)
	decodeOK(t, "wp.search_replace", `{`+base+`,"search":"http://a.example.com","replace":"https://b.example.com","tables":"prefix","dryRun":false}`)
	for name, raw := range map[string]string{
		"path with dots":     `{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/../etc","enabled":true}`,
		"relative path":      `{"cell":` + fc + `,"service":` + fs + `,"path":"srv/project","enabled":true}`,
		"path with space":    `{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/pro ject","enabled":true}`,
		"path with option":   `{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/x --exec=1","enabled":true}`,
		"trailing slash":     `{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/","enabled":true}`,
		"unknown field":      `{` + base + `,"enabled":true,"command":"id"}`,
		"cell is not a cell": `{"cell":"x","service":` + fs + `,"path":"/srv/project/www","enabled":true}`,
	} {
		decodeBad(t, "wp.maintenance", raw)
		_ = name
	}
	for _, raw := range []string{
		`{` + base + `,"search":"-x","replace":"y","tables":"prefix","dryRun":true}`,
		`{` + base + `,"search":"a b","replace":"y","tables":"prefix","dryRun":true}`,
		`{` + base + `,"search":"a","replace":"-y","tables":"prefix","dryRun":true}`,
		`{` + base + `,"search":"a","replace":"a","tables":"prefix","dryRun":true}`,
		`{` + base + `,"search":"a","replace":"b","tables":"x","dryRun":true}`,
		`{` + base + `,"search":"a'; DROP","replace":"b","tables":"all","dryRun":true}`,
	} {
		decodeBad(t, "wp.search_replace", raw)
	}
	for _, raw := range []string{
		`{` + base + `,"mode":"core","core":{"version":"6;id"},"plugins":[],"themes":[],"state":null,"dryRun":false}`,
		`{` + base + `,"mode":"plugins","core":null,"plugins":[],"themes":[],"state":null,"dryRun":false}`,
		`{` + base + `,"mode":"plugins","core":null,"plugins":["../x"],"themes":[],"state":null,"dryRun":false}`,
		`{` + base + `,"mode":"plugins","core":null,"plugins":["Akismet"],"themes":[],"state":null,"dryRun":false}`,
		`{` + base + `,"mode":"themes","core":null,"plugins":["a"],"themes":["b"],"state":null,"dryRun":false}`,
		`{` + base + `,"mode":"plugin_state","core":null,"plugins":[],"themes":[],"state":null,"dryRun":false}`,
		`{` + base + `,"mode":"install","core":null,"plugins":[],"themes":[],"state":null,"dryRun":false}`,
	} {
		decodeBad(t, "wp.update", raw)
	}
	decodeBad(t, "wp.hardening", `{`+base+`,"checks":["default_admin"],"mode":"apply"}`) // advice only: not appliable
	decodeBad(t, "wp.hardening", `{`+base+`,"checks":["rm_rf"],"mode":"check"}`)
	decodeOK(t, "wp.hardening", `{`+base+`,"checks":["default_admin"],"mode":"check"}`)
	decodeBad(t, "wp.admin.reset_password", `{`+base+`,"userLogin":"-x"}`)
	decodeBad(t, "wp.admin.reset_password", `{`+base+`,"userLogin":"a;b"}`)
}

func TestWpErrorStatus(t *testing.T) {
	for code, want := range map[string]int{CodeWpArgumentInvalid: 400, CodeWpInstallNotFound: 404, CodeWpCliFailed: 409} {
		if got := Errorf(code, "x").Status(); got != want {
			t.Errorf("%s: %d", code, got)
		}
	}
}
