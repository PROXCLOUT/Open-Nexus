package ops

import "context"

type graceWaivedKey struct{}

// WithGraceWaived marks a call of `cell.purge_now` / `mail.purge_now`: the
// grace period of the soft delete is skipped. Only the api layer sets it, and
// only after the second signature over exactly that operation (its own
// challenge: the signature of `cell.purge` is no approval to skip the grace).
func WithGraceWaived(ctx context.Context) context.Context {
	return context.WithValue(ctx, graceWaivedKey{}, true)
}

// GraceWaived reports whether the grace period of the soft delete is skipped.
func GraceWaived(ctx context.Context) bool {
	v, _ := ctx.Value(graceWaivedKey{}).(bool)
	return v
}
