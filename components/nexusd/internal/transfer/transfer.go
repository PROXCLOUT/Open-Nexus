// Package transfer pulls a cell export from the source node (cell.import).
package transfer

import (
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
	base, err := ops.NormalizeAddress(from.Address)
	if err != nil {
		return nil, err
	}
	if client == nil {
		client = &http.Client{Timeout: 10 * time.Minute}
	}
	c := *client
	c.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, base+"/v1/exports/"+url.PathEscape(from.ExportID), nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("X-Nexus-Transfer-Token", from.TransferToken)
	resp, err := c.Do(req)
	if err != nil {
		if ue, ok := err.(*url.Error); ok {
			err = ue.Err // url.Error would repeat the URL
		}
		return nil, fmt.Errorf("export fetch: %w", err)
	}
	defer resp.Body.Close()
	switch resp.StatusCode {
	case http.StatusOK:
	case http.StatusNotFound:
		return nil, ops.Errorf(ops.CodeExportNotFound, "export '%s' not found on source", from.ExportID)
	case http.StatusUnauthorized:
		return nil, ops.Errorf(ops.CodeInvalidTransfer, "source rejected the transfer token")
	default:
		return nil, fmt.Errorf("export fetch: source answered HTTP %d", resp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, MaxBytes+1))
	if err != nil {
		return nil, fmt.Errorf("export fetch: %w", err)
	}
	if len(data) > MaxBytes {
		return nil, fmt.Errorf("export fetch: stream exceeds %d bytes", MaxBytes)
	}
	sum := sha256.Sum256(data)
	got := hex.EncodeToString(sum[:])
	if subtle.ConstantTimeCompare([]byte(got), []byte(from.SHA256)) != 1 {
		return nil, ops.Errorf(ops.CodeArgsInvalid, "export sha256 mismatch")
	}
	return data, nil
}
