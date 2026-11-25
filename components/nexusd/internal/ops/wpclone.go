package ops

import "regexp"

// wp.clone (contracts/nexusd-ops.md, "WordPress"): runs in the TARGET cell after cell.clone.

var wpTargetURLRe = regexp.MustCompile(`^https?://[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*(:[0-9]{1,5})?$`)

// WpCloneArgs are the arguments of wp.clone.
type WpCloneArgs struct {
	WpBase
	FromSnapshot       string `json:"fromSnapshot"`
	TargetURL          string `json:"targetUrl"`
	DiscourageIndexing bool   `json:"discourageIndexing"`
	DisableMail        bool   `json:"disableMail"`
}

// Validate checks the base, the snapshot id and the target URL (scheme and host, no path, no trailing slash).
func (a WpCloneArgs) Validate() error {
	if err := a.WpBase.Validate(); err != nil {
		return err
	}
	if !snapID.MatchString(a.FromSnapshot) {
		return invalid("invalid snapshot id")
	}
	if len(a.TargetURL) > 255 || !wpTargetURLRe.MatchString(a.TargetURL) {
		return Errorf(CodeWpArgumentInvalid, "targetUrl must look like https://staging.example.com")
	}
	return nil
}

// WpCloneOptions reports what was set on the copy.
type WpCloneOptions struct {
	BlogPublic int    `json:"blog_public"`
	Mail       string `json:"mail"` // disabled | enabled
}

// WpCloneResult is the result of wp.clone.
type WpCloneResult struct {
	SearchReplaced int            `json:"searchReplaced"`
	Options        WpCloneOptions `json:"options"`
}

func init() {
	// The target cell was just created by cell.clone: nothing of the source is touched, so no protective snapshot.
	def[WpCloneArgs]("wp.clone", Spec{Resource: cellRes(func(a any) string { return a.(WpCloneArgs).Cell }), Async: true})
}
