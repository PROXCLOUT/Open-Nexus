package fake

import (
	"context"
	"sort"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// fakeAI is the simulated p-ai: ai.runtime.set is "ready" at once, models are a set of names (nothing is downloaded).
type fakeAI struct {
	on      bool
	version string
	limits  ops.AiLimits
	allow   []string
	models  map[string]bool
}

func (b *Backend) aiStatusLocked() ops.AiRuntimeStatus {
	st := ops.AiRuntimeStatus{State: "absent", Port: ops.AiPort, LoadedModels: []string{}, AllowCells: []string{}}
	if !b.ai.on {
		return st
	}
	st.State, st.Version, st.Address, st.Limits = "ready", b.ai.version, "10.77.0.8", b.ai.limits
	st.AllowCells = append(st.AllowCells, b.ai.allow...)
	return st
}

// AiRuntimeSet records the wished state of p-ai.
func (b *Backend) AiRuntimeSet(_ context.Context, a ops.AiRuntimeSetArgs) (ops.AiRuntimeStatus, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	v := a.Version
	if v == "" {
		v = ops.AiRuntimeVersion
	}
	if a.Enabled && v != ops.AiRuntimeVersion {
		return ops.AiRuntimeStatus{}, ops.Errorf(ops.CodeAiVersionUnknown, "ollama version %s is not pinned in this nexusd", v)
	}
	changed := b.ai.on != a.Enabled || b.ai.limits != a.Limits
	if !a.Enabled {
		b.ai = fakeAI{}
	} else {
		b.ai.on, b.ai.version, b.ai.limits, b.ai.allow = true, v, a.Limits, append([]string{}, a.AllowCells...)
		if b.ai.models == nil {
			b.ai.models = map[string]bool{}
		}
	}
	st := b.aiStatusLocked()
	st.Changed = changed
	return st, nil
}

// AiRuntimeStatus reports the simulated state.
func (b *Backend) AiRuntimeStatus(context.Context, ops.NoArgs) (ops.AiRuntimeStatus, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.aiStatusLocked(), nil
}

func (b *Backend) aiReadyLocked() error {
	if !b.ai.on {
		return ops.Errorf(ops.CodeAiRuntimeNotReady, "the local AI runtime is absent")
	}
	return nil
}

// AiModelPull adds the model at once.
func (b *Backend) AiModelPull(_ context.Context, a ops.AiModelArgs) (ops.AiModelResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if err := b.aiReadyLocked(); err != nil {
		return ops.AiModelResult{}, err
	}
	b.ai.models[a.Name] = true
	return ops.AiModelResult{Name: a.Name, State: "pulling"}, nil
}

// AiModelDelete removes a model.
func (b *Backend) AiModelDelete(_ context.Context, a ops.AiModelArgs) (ops.AiModelResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if err := b.aiReadyLocked(); err != nil {
		return ops.AiModelResult{}, err
	}
	if !b.ai.models[a.Name] {
		return ops.AiModelResult{}, ops.Errorf(ops.CodeAiModelNotFound, "model '%s' is not in p-ai", a.Name)
	}
	delete(b.ai.models, a.Name)
	return ops.AiModelResult{Name: a.Name, State: "deleted"}, nil
}

// AiModelList lists the simulated models.
func (b *Backend) AiModelList(context.Context, ops.NoArgs) (ops.AiModelList, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if err := b.aiReadyLocked(); err != nil {
		return ops.AiModelList{}, err
	}
	res := ops.AiModelList{Models: []ops.AiModel{}}
	for n := range b.ai.models {
		res.Models = append(res.Models, ops.AiModel{Name: n, State: "ready"})
	}
	sort.Slice(res.Models, func(i, j int) bool { return res.Models[i].Name < res.Models[j].Name })
	return res, nil
}
