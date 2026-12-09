// Package transfer pulls a cell export from the source node (cell.import).
package transfer

import (
	"bytes"
	"context"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// MaxBytes bounds an export stream (fake exports are tiny; real ones are bounded by the cell disk).
const MaxBytes = 256 << 20

// Fetch downloads GET <address>/v1/exports/<id> with the transfer token and
// verifies the sha256. Errors from the source map to export.not_found or
// auth.invalid_transfer_token; transport failures are plain errors (backend.error).
func Fetch(ctx context.Context, from ops.ImportFrom, client *http.Client) ([]byte, error) {
	var buf bytes.Buffer
	if err := FetchTo(ctx, from, client, &buf, MaxBytes); err != nil {
		return nil, err
	}
	return buf.Bytes(), nil
}

// FetchTo streams the export into dst (a file for real, large exports) while
// hashing it, and verifies the sha256 and the size limit at the end. On an
// error dst holds partial data the caller must discard.
func FetchTo(ctx context.Context, from ops.ImportFrom, client *http.Client, dst io.Writer, max int64) error {
	if from.ImportID != "" { // pushed by the relay (move between nodes): no connection from here
		return fetchStaged(ctx, from, dst, max)
	}
	base, err := ops.NormalizeAddress(from.Address)
	if err != nil {
		return err
	}
	if client == nil {
		client = &http.Client{Timeout: 10 * time.Minute}
	}
	c := *client
	c.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, base+"/v1/exports/"+url.PathEscape(from.ExportID), nil)
	if err != nil {
		return err
	}
	req.Header.Set("X-Nexus-Transfer-Token", from.TransferToken)
	resp, err := c.Do(req)
	if err != nil {
		if ue, ok := err.(*url.Error); ok {
			err = ue.Err // url.Error would repeat the URL
		}
		return fmt.Errorf("export fetch: %w", err)
	}
	defer resp.Body.Close()
	switch resp.StatusCode {
	case http.StatusOK:
	case http.StatusNotFound:
		return ops.Errorf(ops.CodeExportNotFound, "export '%s' not found on source", from.ExportID)
	case http.StatusUnauthorized:
		return ops.Errorf(ops.CodeInvalidTransfer, "source rejected the transfer token")
	default:
		return fmt.Errorf("export fetch: source answered HTTP %d", resp.StatusCode)
	}
	h := sha256.New()
	n, err := io.Copy(io.MultiWriter(dst, h), io.LimitReader(resp.Body, max+1))
	if err != nil {
		return fmt.Errorf("export fetch: %w", err)
	}
	if n > max {
		return fmt.Errorf("export fetch: stream exceeds %d bytes", max)
	}
	got := hex.EncodeToString(h.Sum(nil))
	if subtle.ConstantTimeCompare([]byte(got), []byte(from.SHA256)) != 1 {
		return ops.Errorf(ops.CodeArgsInvalid, "export sha256 mismatch")
	}
	return nil
}
