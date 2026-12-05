package ops

import "context"

type metaKey struct{}

// WithMeta lets a backend add identifiers and numbers to the event of the running call (image digest, effective uid, ...).
// Only the api layer sets the sink; the values appear in the local event log, so never secrets and never environment values.
func WithMeta(ctx context.Context, sink map[string]any) context.Context {
	return context.WithValue(ctx, metaKey{}, sink)
}

// AddMeta puts one key into the event metadata of the running call (no sink: no effect).
func AddMeta(ctx context.Context, key string, value any) {
	if m, ok := ctx.Value(metaKey{}).(map[string]any); ok {
		m[key] = value
	}
}
