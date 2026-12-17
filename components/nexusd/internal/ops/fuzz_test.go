package ops

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
)

// N4: every operation has a fuzz target for its argument decoding and
// validation (FuzzArgs_<op>, generated into fuzz_ops_test.go, one line per
// op; TestEveryOpHasAFuzzTarget keeps them complete). `go test` runs the
// seed corpus (f.Add seeds and testdata/fuzz); `make fuzz` fuzzes each
// target for a few seconds.

const (
	fc = `"` + testCell + `"`
	fs = `"` + testSvc + `"`
)

// storeStartSeed is a valid store.script.start argument (store.script.run plus the run id).
func storeStartSeed(phase, script, service string) string {
	s := storeSeed(phase, script, service)
	return s[:len(s)-1] + `,"runId":"job-12345678"}`
}

// storeSeed builds a valid store.script.run argument (the hash must match the script).
func storeSeed(phase, script, service string) string {
	sum := sha256.Sum256([]byte(script))
	sj, _ := json.Marshal(script)
	return `{"cell":` + fc + `,"service":` + service + `,"itemId":"local.demo","version":"1.0.0","phase":"` + phase + `","script":` + string(sj) +
		`,"scriptSha256":"` + hex.EncodeToString(sum[:]) + `","env":{"APP_TOKEN":"secret-value"},"secretKeys":["APP_TOKEN"],"timeoutSeconds":120}`
}

// restic seeds: a valid FTPS target plus the credential class and the op-specific fields.
const rsFTP = `{"type":"ftp","config":{"host":"ftp.example.com","port":21,"username":"backup","path":"/nexus","ftpTls":"explicit"}}`

func rsBase(class, rest string) string {
	return `{"target":` + rsFTP + `,"credentials":{` + class + `:{"password":"pw"}},"passphrase":"` + strings.Repeat("p", 43) + `"` + rest + `}`
}

var (
	limits  = `{"cpu":1,"memoryMB":512,"diskGB":5}`
	deployW = `{"cell":` + fc + `,"service":` + fs + `,"label":"Shop","kind":"website","runtime":"static","source":null,"image":null,"catalog":null,"port":null,"env":{"A":"b"}}`
	deployA = `{"cell":` + fc + `,"service":` + fs + `,"kind":"app","runtime":"image","image":{"name":"nginx","tag":"1","digest":"sha256:` + strings.Repeat("a", 64) + `"},"port":80,"env":null,` +
		`"healthCheck":{"path":"/health","expectedStatus":200,"timeoutSeconds":5,"observeSeconds":60},"limits":` + limits + `,` +
		`"ports":[{"name":"db","proto":"tcp","containerPort":5432,"public":false}],"volumes":[{"name":"data","path":"/var/lib/data","sizeGB":1}],` +
		`"upstream":{"scheme":"http"},"runAsNonRoot":true}`
	deployC = `{"cell":` + fc + `,"service":` + fs + `,"kind":"app","runtime":"compose","source":{"git":"https://h.example/x.git","ref":"main"},"port":80,"env":{"web":{"A":"1"}}}`
	pemKey  = "-----BEGIN PUBLIC KEY-----\\nMCowBQYDK2VwAyEAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\\n-----END PUBLIC KEY-----\\n"
)

const wafSeed = `{"sites":[{"host":"shop.example.com","mode":"block","paranoia":2,"exclusions":[{"ruleId":942100,"target":{"pathPrefix":"/admin","variable":"ARGS","name":"q"},"expiresAt":"2030-01-01T00:00:00Z"}]}],` +
	`"crsVersion":"4.8.0","anomalyThreshold":{"inbound":5,"outbound":4},"bodyLimits":{"requestKb":128,"uploadMb":16},` +
	`"customRules":[{"id":9000001,"mode":"block","secLang":"SecRule REQUEST_URI \"@contains /secret\" \"id:9000001,phase:1,deny,status:403\"","scope":{"host":null}}],"validateOnly":false,"dryRun":null}`

// seedArgs holds valid arguments per op (the committed seed corpus).
var seedArgs = map[string][]string{
	"host.info":           {`null`, `{}`},
	"host.health":         {`null`},
	"node.baseline":       {`{}`},
	"node.activate":       {`{}`},
	"node.info":           {`null`},
	"metrics.sample":      {`null`, `{}`, `{"cells":[` + fc + `]}`},
	"node.isolate":        {`{"evidence":{"memory":true}}`},
	"node.release":        {`{}`},
	"node.decommission":   {`{}`},
	"node.admit":          {`{"nodeId":"node_w1","address":"203.0.113.7:7701","fingerprint":"` + strings.Repeat("ab", 32) + `","keys":["` + pemKey + `"]}`},
	"node.revoke":         {`{"nodeId":"node_w1"}`},
	"node.admitted.list":  {`{}`},
	"node.join.expect":    {`{"nodeId":"node_w1","address":"203.0.113.7:7701","ttlSeconds":900}`},
	"host.keys.rotate":    {`{"add":["` + pemKey + `"],"remove":[]}`},
	"system.update.apply": {`{"version":"1.2.3"}`},
	"cell.create":         {`{"name":` + fc + `,"label":"Mein Shop","isolation":"standard","limits":` + limits + `}`},
	"cell.clone":          {`{"name":` + fc + `,"from":{"cell":` + fc + `,"snapshotId":"snap-1"},"limits":` + limits + `,"copyData":true}`},
	"cell.update_limits":  {`{"name":` + fc + `,"limits":` + limits + `}`},
	"cell.delete":         {`{"name":` + fc + `}`},
	"cell.undelete":       {`{"name":` + fc + `}`},
	"cell.purge":          {`{"name":` + fc + `}`},
	"cell.purge_now":      {`{"name":` + fc + `}`},
	"cell.start":          {`{"name":` + fc + `}`},
	"cell.stop":           {`{"name":` + fc + `}`},
	"cell.list":           {`null`},
	"cell.egress.set":     {`{"name":` + fc + `,"mode":"strict","allow":["a.example.com:443","*.b.example.com:8000-8100","[2001:db8::1]:443"]}`, `{"name":` + fc + `,"mode":"default","allow":["x.example.com:25"]}`},
	"cell.quarantine":     {`{"name":` + fc + `,"evidence":{"memory":true}}`},
	"cell.compare":        {`{"name":` + fc + `,"other":"c-01h00000000000000000000002"}`},
	"cell.release":        {`{"name":` + fc + `,"replacement":"c-01h00000000000000000000002"}`, `{"name":` + fc + `}`},
	"cell.export":         {`{"name":` + fc + `,"snapshotId":"snap-1"}`},
	"cell.import":         {`{"name":` + fc + `,"isolation":"hardened","limits":` + limits + `,"from":{"address":"10.0.0.2:7701","exportId":"exp-abc","transferToken":"nxxt_abcdefghijkl","sha256":"` + strings.Repeat("0", 64) + `"}}`},
	"cell.import.prepare": {`{"sha256":"` + strings.Repeat("0", 64) + `","sizeBytes":1024}`},
	"route.set":           {`{"host":"a.example.com","cell":` + fc + `,"service":` + fs + `,"port":80}`},
	"route.delete":        {`{"host":"a.example.com"}`},
	"route.list":          {`null`},
	"snapshot.create":     {`{"cell":` + fc + `,"label":"before update","quiesce":true}`},
	"snapshot.list":       {`{"cell":` + fc + `}`},
	"snapshot.diff":       {`{"cell":` + fc + `,"id":"snap-1"}`},
	"snapshot.restore":    {`{"cell":` + fc + `,"id":"snap-1"}`},
	"snapshot.delete":     {`{"cell":` + fc + `,"id":"snap-1"}`},
	"build.run": {`{"buildId":"b-01h00000000000000000000001","cell":` + fc + `,"source":{"git":"https://h.example/x.git","ref":"main"},"dockerfile":"docker/Dockerfile",` +
		`"limits":{"cpu":2,"memoryMB":2048,"diskGB":10,"timeoutSeconds":600}}`},
	"compose.check":            {`{"spec":"services:\n  a:\n    privileged: true\n","exceptions":["compose.no_privileged"]}`},
	"workload.deploy":          {deployW, deployA, deployC},
	"image.resolve":            {`{"name":"nginx","tag":"1.27"}`, `{"name":"ghcr.io/org/app","digest":"sha256:` + strings.Repeat("b", 64) + `"}`},
	"workload.logs":            {`{"cell":` + fc + `,"service":` + fs + `,"lines":100}`},
	"workload.start":           {`{"cell":` + fc + `,"service":` + fs + `}`},
	"workload.stop":            {`{"cell":` + fc + `,"service":` + fs + `}`},
	"workload.restart":         {`{"cell":` + fc + `,"service":` + fs + `}`, `{"cell":` + fc + `,"service":` + fs + `,"env":{"K":"v"}}`},
	"workload.status":          {`{"cell":` + fc + `,"service":` + fs + `}`},
	"workload.delete":          {`{"cell":` + fc + `,"service":` + fs + `,"purgeData":true}`},
	"database.create":          {`{"cell":` + fc + `,"service":` + fs + `,"label":"DB","engine":"postgres","version":"16","database":"shop"}`},
	"database.delete":          {`{"cell":` + fc + `,"service":` + fs + `}`},
	"database.rotate_password": {`{"cell":` + fc + `,"service":` + fs + `}`},
	"database.access.set":      {`{"cell":` + fc + `,"service":` + fs + `,"external":true}`, `{"cell":` + fc + `,"service":` + fs + `,"external":false}`},
	"port.set":                 {`{"cell":` + fc + `,"service":` + fs + `,"proto":"tcp","publicPort":25565,"targetPort":25565}`, `{"cell":` + fc + `,"service":` + fs + `,"proto":"udp","publicPort":24454,"targetPort":24454,"from":["203.0.113.0/24"]}`},
	"port.delete":              {`{"cell":` + fc + `,"service":` + fs + `,"proto":"tcp","publicPort":25565}`},
	"port.list":                {`{}`, `{"service":` + fs + `}`},
	"store.script.run":         {storeSeed("install", "echo hi\n", "null"), storeSeed("uninstall", "exit 0\n", `"s-01h00000000000000000000001"`)},
	"store.script.start":       {storeStartSeed("install", "echo hi\n", "null"), storeStartSeed("uninstall", "exit 0\n", `"s-01h00000000000000000000001"`)},
	"store.script.status":      {`{"cell":` + fc + `,"runId":"job-12345678","env":{"APP_TOKEN":"secret-value"},"secretKeys":["APP_TOKEN"]}`, `{"cell":` + fc + `,"runId":"job-12345678"}`},
	"store.script.cancel":      {`{"cell":` + fc + `,"runId":"job-12345678"}`},
	"platform.cell.ensure":     {`{"role":"edge","version":"1.0.0","image":{"digest":"sha256:` + strings.Repeat("a", 64) + `"},"limits":null}`},
	"ai.runtime.set":           {`{"enabled":true,"version":"","limits":{"memoryMB":2560,"diskGB":12,"cpus":2,"keepAliveMinutes":5},"allowCells":[]}`, `{"enabled":false,"limits":{"memoryMB":2560,"diskGB":12,"cpus":2,"keepAliveMinutes":5}}`},
	"ai.runtime.status":        {`{}`},
	"ai.model.pull":            {`{"name":"llama3.2:1b"}`},
	"ai.model.delete":          {`{"name":"library/llama3.2:1b"}`},
	"ai.model.list":            {`{}`},
	"image.approvals.list":     {`{}`},
	"stack.approvals.list":     {`{}`},
	"stack.key.create":         {`{"stackId":"st-01jabcdefghjkmnpqrstvwxyz0"}`},
	"stack.inspect":            {`{"cell":"c-01h00000000000000000000001","stackId":"st-01jabcdefghjkmnpqrstvwxyz0","repo":"ssh://git@github.com/acme/shop.git","ref":"refs/heads/main"}`},
	"stack.key.rotate":         {`{"stackId":"st-01jabcdefghjkmnpqrstvwxyz0"}`},
	"stack.key.delete":         {`{"stackId":"st-01jabcdefghjkmnpqrstvwxyz0"}`},
	"git.key.create":           {`{"cell":"c-01h00000000000000000000001","service":"s-01jabcdefghjkmnpqrstvwxyz0"}`},
	"git.key.rotate":           {`{"cell":"c-01h00000000000000000000001","service":"s-01jabcdefghjkmnpqrstvwxyz0"}`},
	"git.key.delete":           {`{"cell":"c-01h00000000000000000000001","service":"s-01jabcdefghjkmnpqrstvwxyz0"}`},
	"git.check":                {`{"cell":"c-01h00000000000000000000001","service":"s-01jabcdefghjkmnpqrstvwxyz0","git":"ssh://git@github.com/acme/shop.git","ref":"main"}`},
	"platform.cell.status":     {`{}`, `{"role":"mail"}`},
	"ingress.tunnel.set":       {`{"enabled":true,"tunnelToken":"abcdefghijklmnopqrstuvwxyz0123456789==","originUrl":"http://127.0.0.1:18080"}`, `{"enabled":false,"originUrl":"http://127.0.0.1:18080"}`},
	"ingress.tunnel.status":    {`{}`},
	"cron.set":                 {`{"cell":` + fc + `,"jobs":[{"id":"job12345678","schedule":"*/5 * * * *","timezone":"Europe/Berlin","command":"php artisan schedule:run","service":null,"enabled":true,"timeoutSeconds":300}]}`},
	"cron.run":                 {`{"cell":` + fc + `,"jobId":"job12345678"}`},
	"files.list":               {`{"cell":` + fc + `,"service":null,"path":"/","limit":100}`},
	"files.stat":               {`{"cell":` + fc + `,"service":` + fs + `,"path":"/www/index.php"}`},
	"files.read":               {`{"cell":` + fc + `,"service":null,"path":"/www/index.php","maxBytes":65536}`},
	"terminal.open":            {`{"cell":` + fc + `,"service":null,"cols":120,"rows":30,"maxMinutes":30,"idleMinutes":10,"record":false}`},
	"files.download.prepare":   {`{"cell":` + fc + `,"service":` + fs + `,"path":"/www/archive.zip","maxBytes":1073741824}`},
	"workload.upload.prepare":  {`{"cell":` + fc + `,"service":"s-01jabcdefghjkmnpqrstvwxyz0","name":"0123456789abcdef01234567.zip","maxBytes":209715200}`},
	"workload.upload.inspect":  {`{"cell":` + fc + `,"service":"s-01jabcdefghjkmnpqrstvwxyz0","name":"0123456789abcdef01234567.zip"}`},
	"files.upload.prepare":     {`{"cell":` + fc + `,"service":null,"dir":"/www","name":"photo 1.png","maxBytes":104857600,"overwrite":false}`},
	"files.write":              {`{"cell":` + fc + `,"service":null,"path":"/www/index.html","content":"<h1>hi</h1>\n","expectedMtime":null,"mode":"0644","overwrite":false}`},
	"files.move":               {`{"cell":` + fc + `,"service":null,"from":["/a.txt"],"to":"/b.txt","overwrite":false}`},
	"files.copy":               {`{"cell":` + fc + `,"service":null,"from":["/a.txt"],"to":"/b.txt","overwrite":true,"recursive":true}`},
	"files.delete":             {`{"cell":` + fc + `,"service":null,"paths":["/old.txt"],"recursive":true}`},
	"files.mkdir":              {`{"cell":` + fc + `,"service":null,"path":"/www/new","parents":true}`},
	"files.chmod":              {`{"cell":` + fc + `,"service":null,"paths":["/a.txt"],"mode":"0640","recursive":false}`},
	"files.extract":            {`{"cell":` + fc + `,"service":null,"archive":"/a.zip","target":"/www","format":"zip","limits":{"maxBytes":1048576,"maxFiles":1000}}`},
	"files.compress":           {`{"cell":` + fc + `,"service":null,"paths":["/www"],"target":"/www.tar.gz","format":"tar.gz"}`},
	"dbadmin.start":            {`{"cell":` + fc + `,"service":` + fs + `,"tool":"phpmyadmin","sessionToken":"` + strings.Repeat("a", 43) + `","ttlSeconds":3600,"idleSeconds":900,"readOnly":true,"credentialRef":"cell-secret:` + testSvc + `/DB_PASSWORD"}`},
	"dbadmin.stop":             {`{"cell":` + fc + `,"service":` + fs + `}`},
	"mail.webmail.set":         {`{"enabled":true,"hostname":"webmail.host.example","calendar":true,"contacts":true,"productName":"Post","logoUrl":"https://host.example/logo.png"}`, `{"enabled":false,"hostname":null,"calendar":false,"contacts":false,"productName":"Webmail","logoUrl":null}`},
	"mail.webmail.login.set":   {`{"tokenHash":"` + strings.Repeat("ab", 32) + `","address":"info@alpha.example","expiresInSeconds":120}`},
	"php.config.set":           {`{"cell":` + fc + `,"service":` + fs + `,"version":"8.3","ini":{"memory_limit":"256M","display_errors":"0"},"fpm":{"pm":"dynamic","maxChildren":5,"maxRequests":500},"extensions":["intl"],"disableFunctions":["exec"]}`},
	"runtime.install":          {`{"cell":` + fc + `,"service":` + fs + `,"kind":"php","version":"8.4","settings":{"engine":"php-fpm","workerMode":false,"extensions":["intl","mbstring"],"memoryLimit":"256M","uploadMaxFilesize":"64M","postMaxSize":"64M","maxExecutionTime":60,"maxInputVars":1000,"opcache":{"enabled":true,"validateTimestamps":true}}}`, `{"cell":` + fc + `,"service":` + fs + `,"kind":"node","version":"22","settings":{"packageManager":"npm","installCommand":["npm","ci"],"buildCommand":null,"startCommand":["npm","start"],"requireLockfile":true,"workingDirectory":".","nodeEnv":"production"}}`},
	"backup.restic.init":       {rsBase(`"write"`, ``)},
	"backup.restic.backup":     {rsBase(`"write"`, `,"cell":`+fc+`,"snapshotId":"snap-1","tags":["policy:p1"],"excludes":["*.tmp"],"limits":{"uploadKbps":1024,"downloadKbps":null,"connections":5},"hooks":["database.flush"],"databases":true,"mail":false`), rsBase(`"write"`, `,"cell":"platform","snapshotId":null,"tags":[],"excludes":[],"limits":{"uploadKbps":null,"downloadKbps":null,"connections":0},"hooks":[]`)},
	"backup.restic.check":      {rsBase(`"read"`, `,"readData":"subset","subsetPercent":5`), rsBase(`"read"`, `,"readData":"none","subsetPercent":0`)},
	"backup.restic.restore":    {rsBase(`"read"`, `,"resticSnapshotId":"0123abcd","to":{"cell":`+fc+`,"mode":"files","paths":["/app/file-1.dat"],"overwrite":false}`), rsBase(`"read"`, `,"resticSnapshotId":"0123abcd","to":{"cell":`+fc+`,"mode":"new_cell","overwrite":false}`)},
	"backup.restic.forget":     {rsBase(`"maintenance"`, `,"policy":{"hourly":0,"daily":7,"weekly":4,"monthly":6,"yearly":0},"prune":true,"dryRun":false`), rsBase(`"read"`, `,"policy":{"hourly":24,"daily":7,"weekly":4,"monthly":6,"yearly":1},"prune":false,"dryRun":true`)},
	"backup.restic.status":     {rsBase(`"read"`, ``)},
	"backup.restic.snapshots":  {rsBase(`"read"`, ``), rsBase(`"read"`, `,"cell":`+fc)},
	"backup.restic.ls":         {rsBase(`"read"`, `,"resticSnapshotId":"0123abcd","path":"/","limit":500`)},
	"backup.restic.verify":     {rsBase(`"read"`, `,"resticSnapshotId":"0123abcd","cell":`+fc)},
	"backup.target.test":       {`{"target":` + rsFTP + `,"credentials":{"write":{"password":"pw"}},"probe":true}`},
	"ssh.user.set":             {`{"cell":` + fc + `,"service":null,"login":"deploy@myshop","username":"deploy","publicKeys":["ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkDzLZ0RJ3mj06D9iP6WkrHv5l0BAwEYQg8noAa"],"passwordHash":null,"shell":false,"enabled":true}`},
	"ssh.user.delete":          {`{"cell":` + fc + `,"login":"deploy@myshop"}`},
	"node.ports.set":           {`{"forwards":[]}`, `{"forwards":[{"role":"edge","proto":"tcp","hostPort":443,"cellPort":443,"from":["203.0.113.0/24"]},{"role":"ssh","proto":"tcp","hostPort":2222,"cellPort":22}]}`},
	"inventory.collect":        {`{"scope":"node","include":["apt"]}`, `{"scope":"cell","cell":` + fc + `,"include":["apt","npm","composer","wordpress"]}`, `{"scope":"platform_cell","role":"edge","include":["apt","sbom"]}`},
	"wp.clone":                 {`{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www","fromSnapshot":"snap1","targetUrl":"https://staging.example.com","discourageIndexing":true,"disableMail":true}`},
	"ssh.gateway.set":          {`{"enabled":true,"port":2222,"allowedKeyTypes":["ed25519","ecdsa","rsa"],"rsaMinBits":3072,"ftps":{"enabled":false}}`},
	"mail.domain.set": {
		`{"domain":"alpha.example","dkim":{"selector":"nx1","generate":true},"catchAll":null,"maxMessageMB":25,"relay":{"mode":"direct"},"spam":{"level":"balanced","action":"mark","allowList":[],"blockList":[],"virusScan":true},"sendLimitPerHour":500,"dmarcReports":true,"greylisting":false,"antivirus":{"enabled":true,"action":"quarantine"},"quarantineRetentionDays":14}`,
		`{"domain":"alpha.example","dkim":{"selector":"nx2","generate":false},"catchAll":"info@alpha.example","maxMessageMB":50,"relay":{"mode":"smarthost","host":"smtp.relay.example","port":587,"username":"user@relay.example","password":"s3cret!x"},"spam":{"level":"custom","score":12.5,"action":"junk_folder","allowList":["friend@example.org","@partner.example"],"blockList":["bad.example"],"virusScan":false},"sendLimitPerHour":null,"dmarcReports":false,"greylisting":true,"antivirus":{"enabled":false,"action":"tag"},"quarantineRetentionDays":30}`,
	},
	"mail.domain.delete": {`{"domain":"alpha.example"}`},
	"mail.mailbox.set": {
		`{"domain":"alpha.example","localPart":"info","passwordHash":"{ARGON2ID}$argon2id$v=19$m=65536,t=4,p=1$c2FsdHNhbHRzYWx0$aGFzaGhhc2hoYXNoaGFzaGhhc2g","quotaMB":1024,"enabled":true,"sendLimitPerHour":null,"displayName":"Info Team","forward":["a@example.org"],"forwardKeepCopy":true,"autoresponder":{"enabled":true,"subject":"Abwesend","body":"Zurueck am Montag.\nViele Gruesse","from":"info@alpha.example","until":"2026-12-24"}}`,
		`{"domain":"alpha.example","localPart":"a.b+c","quotaMB":50,"enabled":false,"sendLimitPerHour":10}`,
	},
	"mail.mailbox.delete":     {`{"domain":"alpha.example","localPart":"info"}`},
	"mail.purge":              {`{"domain":"alpha.example"}`, `{"domain":"alpha.example","localPart":"info"}`},
	"mail.purge_now":          {`{"domain":"alpha.example"}`, `{"domain":"alpha.example","localPart":"info"}`},
	"mail.alias.set":          {`{"domain":"alpha.example","source":"sales","destinations":["a@alpha.example","b@example.org"],"keepCopy":false}`, `{"domain":"alpha.example","source":"*","destinations":["info@alpha.example"],"keepCopy":true}`},
	"mail.alias.delete":       {`{"domain":"alpha.example","source":"sales"}`},
	"mail.dkim.rotate":        {`{"domain":"alpha.example","selector":"nx2"}`},
	"mail.queue.status":       {`{}`},
	"mail.queue.list":         {`{"status":"all","limit":50,"offset":0}`, `{"status":"held","limit":200,"offset":10}`},
	"mail.queue.action":       {`{"action":"retry","ids":["4F2A1B3C5D"]}`, `{"action":"flush","ids":[]}`, `{"action":"delete","ids":["4F2A1B3C5D","ABCDEF1234"]}`},
	"mail.quarantine.list":    {`{"domain":"alpha.example","reason":"all","limit":50,"offset":0}`},
	"mail.quarantine.release": {`{"domain":"alpha.example","id":"4F2A1B3C5D"}`},
	"mail.quarantine.delete":  {`{"domain":"alpha.example","id":"4F2A1B3C5D"}`},
	"mail.spam.stats":         {`{"domain":null,"days":30}`, `{"domain":"alpha.example","days":7}`},
	"mail.selftest":           {`{"hostname":"mail.host.example"}`},
	"mail.cert.sync":          {`{"hostname":"mail.host.example"}`},
	"mail.replication.set":    {`{"role":"none","peer":null,"domains":[]}`, `{"role":"primary","peer":{"address":"10.0.0.2","nodeKey":"c29tZW5vZGVrZXlieXRlcw=="},"domains":["alpha.example"]}`},
	"dns.zone.set": {`{"zone":"example.com","kind":"primary","nameservers":["ns1.example.net","ns2.example.net"],"soaContact":"hostmaster.example.com","defaultTtl":3600,"dnssec":true,"notify":["10.9.0.2"]}`,
		`{"zone":"example.org","kind":"secondary","nameservers":["ns1.example.net"],"soaContact":"hostmaster.example.org","defaultTtl":300,"dnssec":false,"masters":["10.9.0.1"],"tsigKey":"axfr-main"}`},
	"dns.zone.delete":   {`{"zone":"example.com"}`},
	"dns.zone.status":   {`{}`, `{"zone":"example.com"}`},
	"dns.record.set":    {`{"zone":"example.com","rrsets":[{"name":"www.example.com","type":"A","ttl":300,"records":["192.0.2.1","192.0.2.2"]},{"name":"example.com","type":"MX","ttl":3600,"records":["10 mail.example.com."]},{"name":"example.com","type":"TXT","ttl":300,"records":["\"v=spf1 mx -all\""]},{"name":"_sip._tcp.example.com","type":"SRV","ttl":300,"records":["10 5 5060 sip.example.com."]},{"name":"example.com","type":"CAA","ttl":300,"records":["0 issue \"letsencrypt.org\""]},{"name":"*.example.com","type":"AAAA","ttl":300,"records":["2001:db8::1"]},{"name":"app.example.com","type":"CNAME","ttl":300,"records":["www.example.com."]}]}`},
	"dns.record.delete": {`{"zone":"example.com","rrsets":[{"name":"www.example.com","type":"A"},{"name":"example.com","type":"TXT"}]}`},
	"dns.secondary.set": {`{"tsigKeyName":"axfr-main","tsigSecret":"` + strings.Repeat("QUJD", 10) + `","algorithm":"hmac-sha256","allowAxfrFrom":["10.9.0.0/24"],"notifyTo":["10.9.0.2"]}`},
	"edge.route.set": {`{"host":"*.apps.example.com","cell":"p-edge","service":"-","port":0,"tls":{"issuer":"letsencrypt","challenge":"dns-01","wildcard":true}}`,
		`{"host":"shop.example.com","cell":` + fc + `,"service":` + fs + `,"port":80,"tls":{"issuer":"letsencrypt-staging","challenge":null,"wildcard":false}}`,
		`{"host":"shop.example.com","cell":` + fc + `,"service":` + fs + `,"port":80,"tls":{"issuer":"none","challenge":null,"wildcard":false}}`},
	"edge.cert.status": {`{}`, `{"host":"*.apps.example.com"}`},
	"edge.cert.renew":  {`{"host":"shop.example.com"}`},
	"edge.cert.delete": {`{"host":"*.apps.example.com"}`},
	"edge.acme.set": {`{"email":"ops@example.com","staging":false,"dns01":{"provider":"cloudflare","apiToken":"cfut_0123456789abcdefghijklmnopqrstuvwxyz"},"renewBeforeDays":30}`,
		`{"email":"ops@example.com","staging":true,"accountKeyPem":"-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg\n-----END PRIVATE KEY-----\n","dns01":{"provider":null},"renewBeforeDays":20}`},
	"edge.acme.dns01.set": {`{"provider":"cloudflare","apiToken":"cfut_0123456789abcdefghijklmnopqrstuvwxyz"}`, `{"provider":null}`},
	"waf.config.set":      {wafSeed, `{"sites":[],"crsVersion":"4.8.0","anomalyThreshold":{"inbound":5,"outbound":4},"bodyLimits":{"requestKb":128,"uploadMb":16},"customRules":[],"validateOnly":true,"dryRun":{"secLang":"","paranoia":2,"includeCrs":true,"samples":[{"method":"GET","path":"/a?x=%27%20or%201%3D1","headers":{"Host":"a.example.com"},"body":""}]}}`},
	"ips.config.set": {`{"engine":"crowdsec","scenarios":[{"id":"sshd","enabled":true,"maxRetry":5,"findTimeSeconds":600,"banDurationSeconds":3600}],"banDurationSeconds":3600,"allowlist":["10.0.0.1","192.0.2.0/24"],"communityBlocklist":true,"shareSignals":false,"console":{"enrollmentKey":"abcdefghij0123456789","enabled":true},"protectedServices":["web","ssh"]}`,
		`{"engine":"fail2ban","scenarios":[],"banDurationSeconds":600,"allowlist":["127.0.0.1"],"communityBlocklist":false,"shareSignals":false,"console":null,"protectedServices":[]}`},
	"ips.decisions.list":         {`{"active":true,"origin":"manual","limit":100,"cursor":"dec-000001"}`, `{"active":false,"limit":1}`},
	"ips.ban":                    {`{"target":"203.0.113.7","durationSeconds":3600,"reason":"Brute force: ssh, 10 tries."}`, `{"target":"2001:db8::/48","durationSeconds":60,"reason":"x"}`},
	"ips.unban":                  {`{"decisionId":"dec-000001"}`},
	"malware.scan.start":         {`{"scanId":"scan-0001abcd","cell":` + fc + `,"paths":["www","uploads/2026"],"exclude":["*.log","cache/*"],"maxFileSizeMb":25,"maxScanSizeMb":4096,"maxFiles":100000,"timeoutSeconds":1800,"engines":["clamav","yara"],"onlyChangedSince":"2026-11-01T00:00:00Z","concurrency":2}`},
	"malware.scan.status":        {`{"scanId":"scan-0001abcd"}`},
	"malware.scan.report":        {`{"scanId":"scan-0001abcd","cursor":"10","limit":100}`},
	"malware.scan.cancel":        {`{"scanId":"scan-0001abcd"}`},
	"malware.signatures.update":  {`{}`, `{"mirrorUrl":"https://mirror.example.com/clamav"}`},
	"malware.quarantine.move":    {`{"cell":` + fc + `,"path":"www/shell.php","sha256":"` + strings.Repeat("a", 64) + `","scanId":"scan-0001abcd"}`},
	"malware.quarantine.restore": {`{"cell":` + fc + `,"quarantineId":"q-aaaaaaaa-0001","keepNonExecutable":true}`},
	"malware.quarantine.delete":  {`{"cell":` + fc + `,"quarantineId":"q-aaaaaaaa-0001"}`},
	"wp.inventory":               {`{"cell":` + fc + `,"service":` + fs + `}`, `{"cell":` + fc + `,"service":` + fs + `,"paths":["/srv/project/www","/srv/project/blog"]}`},
	"wp.update": {
		`{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www","mode":"core","core":{"version":"6.7.1"},"plugins":[],"themes":[],"state":null,"dryRun":false}`,
		`{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www","mode":"plugins","core":null,"plugins":["akismet","*"],"themes":[],"state":null,"dryRun":true}`,
		`{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www","mode":"themes","core":null,"plugins":[],"themes":["twentytwentyfour"],"state":null,"dryRun":false}`,
		`{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www","mode":"plugin_state","core":null,"plugins":[],"themes":[],"state":{"slug":"akismet","active":false},"dryRun":false}`,
	},
	"wp.maintenance":          {`{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www","enabled":true}`},
	"wp.hardening":            {`{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www","checks":["debug_off","xmlrpc_disabled"],"mode":"apply"}`, `{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www","checks":[],"mode":"check"}`},
	"wp.admin.reset_password": {`{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www"}`, `{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www","userLogin":"site admin"}`},
	"wp.search_replace":       {`{"cell":` + fc + `,"service":` + fs + `,"path":"/srv/project/www","search":"http://old.example.com","replace":"https://new.example.com","tables":"prefix","dryRun":true}`},
}

// Generic hostile seeds, tried against every op.
var hostileSeeds = []string{
	``, `null`, `{}`, `[]`, `"x"`, `0`, `{"x":1}`, `{"name":"; rm -rf /"}`, `{"cell":"$(id)"}`, `{"name":` + fc + `}{"x":1}`,
	`{"name":` + fc + `,"name":"c-01h00000000000000000000002"}`, "{\"name\":\"" + testCell + "\\n\"}", `{"limits":{"cpu":-1}}`,
	`{"env":{"A":1}}`, `{"allow":[null]}`, `{"spec":null}`,
}

// validationCodes are the further codes an argument decoder may answer.
var validationCodes = map[string]bool{
	CodePlatformRoleInvalid: true, CodeIngressOrigin: true, CodeFilesPathInvalid: true, CodeFilesPathDenied: true,
	CodeWafDirectiveForbidden: true, CodeWafRuleIDConflict: true, CodeMalwareSignatureSourceInvalid: true,
	CodeFilesModeInvalid: true, CodeFilesTooLarge: true, CodeStoreScriptHash: true, CodeSshKeyInvalid: true,
	CodeBackupTargetInvalid: true, CodeDNSRecordInvalid: true,
}

// forbidden are characters that must never survive validation in
// identifier-like fields: shell metacharacters and control characters.
const forbidden = ";&|$`<>\\\"'"

// freeText are the fields that may carry arbitrary (but never executed)
// text; everything else is identifier-like.
var freeText = map[string]bool{"content": true, "label": true, "spec": true, "env": true, "inputs": true, "add": true, "remove": true, "keys": true, "script": true, "html": true, "logoSvg": true, "secLang": true, "headers": true, "body": true, "records": true, "accountKeyPem": true, "passwordHash": true, "password": true, "displayName": true, "subject": true}

func walk(t *testing.T, key string, v any) {
	switch x := v.(type) {
	case map[string]any:
		for k, c := range x {
			if freeText[k] {
				continue
			}
			walk(t, k, c)
		}
	case []any:
		for _, c := range x {
			walk(t, key, c)
		}
	case string:
		if strings.IndexFunc(x, func(r rune) bool { return r < 0x20 || r == 0x7f }) >= 0 || strings.ContainsAny(x, forbidden) {
			t.Fatalf("field %q accepted shell metacharacters or control characters: %q", key, x)
		}
	}
}

// checkArgs is the oracle of all fuzz targets.
func checkArgs(t *testing.T, op string, data []byte) {
	spec := Specs[op]
	args, e := spec.Decode(data)
	if e != nil {
		if e.Code != CodeArgsInvalid && e.Code != CodeOpInvalid && e.Code != CodePort25Forbidden && e.Code != CodeEgressInvalid && !validationCodes[e.Code] {
			t.Fatalf("unexpected error code %q", e.Code)
		}
		return
	}
	// stable: re-encoding the validated args decodes to the same value
	first, err := json.Marshal(args)
	if err != nil {
		t.Fatal(err)
	}
	again, e := spec.Decode(first)
	if e != nil {
		t.Fatalf("validated args do not survive a round trip: %v\n%s", e, first)
	}
	second, _ := json.Marshal(again)
	if !reflect.DeepEqual(first, second) {
		t.Fatalf("round trip changed args:\n%s\n%s", first, second)
	}
	var tree any
	if err := json.Unmarshal(first, &tree); err != nil {
		t.Fatal(err)
	}
	walk(t, "", tree)
	if spec.Target != nil {
		if tg := spec.Target(args); strings.ContainsAny(tg, "\n\r\x00") || tg == "" && op != "backup.restic.forget" { // forget: a dry run needs no approval
			t.Fatalf("approval target must be a single non-empty line: %q", tg)
		}
	}
	if spec.Resource != nil {
		spec.Resource(args)
	}
	if spec.Destructive != nil {
		spec.Destructive(args)
	}
}

func fuzzOp(f *testing.F, op string) {
	for _, s := range seedArgs[op] {
		f.Add([]byte(s))
	}
	for _, s := range hostileSeeds {
		f.Add([]byte(s))
	}
	f.Fuzz(func(t *testing.T, data []byte) { checkArgs(t, op, data) })
}

func TestSeedsAreValid(t *testing.T) {
	for _, op := range OpNames() {
		if len(seedArgs[op]) == 0 {
			t.Errorf("%s: no seed", op)
		}
		for i, s := range seedArgs[op] {
			_, e := Specs[op].Decode([]byte(s))
			invalidOK := op == "cell.egress.set" && i == 1 // port 25 seed is deliberately rejected
			if (e != nil) != invalidOK {
				t.Errorf("%s seed %d: %v", op, i, e)
			}
		}
	}
}

// TestEveryOpHasAFuzzTarget fails if an op has no FuzzArgs_ function (N4:
// a new op without schema and fuzz test is not accepted).
func TestEveryOpHasAFuzzTarget(t *testing.T) {
	src, err := os.ReadFile("fuzz_ops_test.go")
	if err != nil {
		t.Fatal(err)
	}
	for _, op := range OpNames() {
		if !strings.Contains(string(src), fmt.Sprintf("func FuzzArgs_%s(", fuzzName(op))) {
			t.Errorf("op %s has no FuzzArgs target; run `make fuzz-gen`", op)
		}
	}
}

func fuzzName(op string) string { return strings.NewReplacer(".", "_").Replace(op) }

// TestWriteSeedCorpus writes the seeds as testdata/fuzz corpus files. It only
// runs with NEXUSD_WRITE_SEEDS=1 (`make fuzz-gen`).
func TestWriteSeedCorpus(t *testing.T) {
	if os.Getenv("NEXUSD_WRITE_SEEDS") == "" {
		t.Skip("set NEXUSD_WRITE_SEEDS=1 to regenerate testdata/fuzz")
	}
	gen := "// Code generated by `make fuzz-gen`; DO NOT EDIT.\n\npackage ops\n\nimport \"testing\"\n\n"
	for _, op := range OpNames() {
		gen += fmt.Sprintf("func FuzzArgs_%s(f *testing.F) { fuzzOp(f, %q) }\n\n", fuzzName(op), op)
	}
	if err := os.WriteFile("fuzz_ops_test.go", []byte(gen), 0o644); err != nil {
		t.Fatal(err)
	}
	for _, op := range OpNames() {
		dir := filepath.Join("testdata", "fuzz", "FuzzArgs_"+fuzzName(op))
		if err := os.MkdirAll(dir, 0o755); err != nil {
			t.Fatal(err)
		}
		for i, s := range seedArgs[op] {
			body := fmt.Sprintf("go test fuzz v1\n[]byte(%q)\n", s)
			if err := os.WriteFile(filepath.Join(dir, fmt.Sprintf("seed%02d", i)), []byte(body), 0o644); err != nil {
				t.Fatal(err)
			}
		}
	}
}
