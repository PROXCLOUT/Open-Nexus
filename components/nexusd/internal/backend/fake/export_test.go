package fake

import (
	"encoding/json"
	"net/http"
	"strconv"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func mustJSON(v any) []byte {
	b, _ := json.Marshal(v)
	return b
}

// exportHandler mimics GET /v1/exports/{id} of the api package (which cannot
// be imported from here without a cycle in tests of other packages).
func exportHandler(b *Backend) http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /v1/exports/{id}", func(w http.ResponseWriter, r *http.Request) {
		data, err := b.OpenExport(r.PathValue("id"), r.Header.Get("X-Nexus-Transfer-Token"))
		if err != nil {
			w.WriteHeader(err.(*ops.Error).Status())
			return
		}
		w.Header().Set("Content-Length", strconv.Itoa(len(data)))
		w.Write(data)
	})
	return mux
}
