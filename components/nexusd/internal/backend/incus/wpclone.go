package incus

import (
	"context"
	"strconv"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// wp.clone on Incus: runs in the TARGET cell after cell.clone. NOT TESTED ON A REAL HOST (Incus mock only). It only
// uses allowlisted WP-CLI calls of wordpress.go (wpRun/wpExec; the allowlist is ops/wpargv.go) and one fixed file.
//
//  1. read `siteurl` and replace it by targetUrl in all tables of the prefix (serialisation safe, guid untouched; the
//     same call as wp.search_replace without dry run). The target cell is new, so no protective snapshot is taken.
//  2. discourageIndexing: `option update blog_public 0` (the only writable option of the allowlist).
//  3. disableMail: a must-use plugin with fixed content short-circuits wp_mail() (filter pre_wp_mail returns false).
//
// fromSnapshot is validated and appears in the audit event only; the replacement is computed from the copy itself.
// Secrets are not copied by cell.clone, nothing here reads or writes any.

const (
	muMailOffFile = "nexus-staging-mail-off.php"
	muMailOffBody = "<?php\n// Managed by OpenNexus OS (staging copy): wp_mail() sends nothing. Delete this file to send mail again.\nadd_filter( 'pre_wp_mail', '__return_false' );\n"
)

// WpClone prepares a cloned WordPress as a staging site.
func (b *Backend) WpClone(ctx context.Context, a ops.WpCloneArgs) (ops.WpCloneResult, error) {
	path, err := b.wpInstallPath(ctx, a.Cell, a.Path)
	if err != nil {
		return ops.WpCloneResult{}, err
	}
	old, err := b.wpRun(ctx, a.Cell, path, ops.WpRead("option", "get", "siteurl"))
	if err != nil || old == "" {
		return ops.WpCloneResult{}, ops.Errorf(ops.CodeWpCliFailed, "the site address of the copy is not readable")
	}
	res := ops.WpCloneResult{Options: ops.WpCloneOptions{BlogPublic: 1, Mail: "enabled"}}
	if old != a.TargetURL {
		sr, err := b.WpSearchReplace(ctx, ops.WpSearchReplaceArgs{WpBase: ops.WpBase{Cell: a.Cell, Service: a.Service, Path: path}, Search: old, Replace: a.TargetURL, Tables: "prefix"})
		if err != nil {
			return ops.WpCloneResult{}, err
		}
		res.SearchReplaced = sr.Replacements
	}
	if a.DiscourageIndexing {
		if _, err := b.wpRun(ctx, a.Cell, path, ops.WpWrite("option", "update", "blog_public", "0")); err != nil {
			return res, err
		}
	}
	if v, err := b.wpRun(ctx, a.Cell, path, ops.WpRead("option", "get", "blog_public")); err == nil {
		if n, perr := strconv.Atoi(strings.TrimSpace(v)); perr == nil {
			res.Options.BlogPublic = n
		}
	}
	mu := path + "/wp-content/mu-plugins/" + muMailOffFile
	if a.DisableMail && !b.fileExists(ctx, a.Cell, mu) {
		if _, err := b.run(ctx, a.Cell, []string{"/usr/bin/mkdir", "-p", "--", path + "/wp-content/mu-plugins"}, execOpts{User: projectUID, Group: projectUID}); err != nil {
			return res, err
		}
		if err := b.putFile(ctx, a.Cell, mu, []byte(muMailOffBody), "0644", projectUID, projectUID); err != nil {
			return res, err
		}
		res.Options.Mail = "disabled"
	}
	if b.fileExists(ctx, a.Cell, mu) {
		res.Options.Mail = "disabled"
	}
	_, _ = b.wpRun(ctx, a.Cell, path, ops.WpWrite("cache", "flush")) // best effort: the cache must not show the old address
	return res, nil
}
