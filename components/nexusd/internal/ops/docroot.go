package ops

import "regexp"

var docRootSegment = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$`)

// ValidDocumentRoot checks the start directory of a website: "" or "." (the web root itself), otherwise a normalized
// relative path of at most 10 levels (letters, digits, dot, dash, underscore per level); no "..", no absolute path,
// no "//", no trailing slash. The strict alphabet also keeps the value safe inside the Caddyfile.
func ValidDocumentRoot(s string) error {
	if s == "" || s == "." {
		return nil
	}
	if len(s) > 255 {
		return Errorf(CodeArgsInvalid, "documentRoot is too long")
	}
	n := 1
	for _, c := range s {
		if c == '/' {
			n++
		}
	}
	if n > 10 {
		return Errorf(CodeArgsInvalid, "documentRoot is nested too deeply (10 levels at most)")
	}
	start := 0
	for i := 0; i <= len(s); i++ {
		if i == len(s) || s[i] == '/' {
			seg := s[start:i]
			if seg == ".." || !docRootSegment.MatchString(seg) {
				return Errorf(CodeArgsInvalid, "documentRoot must be a normalized relative path (letters, digits, . - _ per level; no .., no leading or trailing /)")
			}
			start = i + 1
		}
	}
	return nil
}

// WebsiteRoot joins the web root and a validated documentRoot ("" and "." stay the web root).
func WebsiteRoot(www, documentRoot string) string {
	if documentRoot == "" || documentRoot == "." {
		return www
	}
	return www + "/" + documentRoot
}
