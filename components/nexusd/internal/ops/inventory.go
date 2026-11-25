package ops

// inventory.collect (contracts/nexusd-ops.md, "Inventar für den Schwachstellen-Abgleich"): read only, names, versions
// and paths, never contents.

// MaxInventoryComponents bounds one result.
const MaxInventoryComponents = 50000

var inventoryInclude = map[string]bool{"apt": true, "npm": true, "composer": true, "sbom": true, "wordpress": true}

var platformRoles = map[string]bool{"edge": true, "dns": true, "mail": true, "ssh": true, "scan": true, "panel": true}

// InventoryCollectArgs are the arguments of inventory.collect.
type InventoryCollectArgs struct {
	Scope   string   `json:"scope"` // node | cell | platform_cell
	Cell    string   `json:"cell,omitempty"`
	Role    string   `json:"role,omitempty"`
	Include []string `json:"include"`
}

// Validate checks scope, target and the include list.
func (a InventoryCollectArgs) Validate() error {
	switch a.Scope {
	case "node":
		if a.Cell != "" || a.Role != "" {
			return invalid("scope node takes neither cell nor role")
		}
	case "cell":
		if err := ValidName(a.Cell); err != nil {
			return err
		}
		if a.Role != "" {
			return invalid("scope cell takes no role")
		}
	case "platform_cell":
		if !platformRoles[a.Role] {
			return invalid("scope platform_cell needs a role")
		}
		if a.Cell != "" {
			return invalid("scope platform_cell takes no cell")
		}
	default:
		return invalid("scope must be node, cell or platform_cell")
	}
	if len(a.Include) == 0 || len(a.Include) > len(inventoryInclude) {
		return invalid("include needs 1-%d entries", len(inventoryInclude))
	}
	seen := map[string]bool{}
	for _, i := range a.Include {
		if !inventoryInclude[i] || seen[i] {
			return invalid("include: unknown or duplicate entry")
		}
		seen[i] = true
	}
	return nil
}

// Has reports whether the include list names s.
func (a InventoryCollectArgs) Has(s string) bool {
	for _, i := range a.Include {
		if i == s {
			return true
		}
	}
	return false
}

// InventoryComponent is one installed component.
type InventoryComponent struct {
	Ecosystem     string  `json:"ecosystem"` // debian | npm | packagist | oci | wordpress | go
	Name          string  `json:"name"`
	Version       string  `json:"version"`
	Purl          string  `json:"purl"`
	Source        string  `json:"source"` // apt | npm_lock | composer_lock | sbom | wp
	Path          *string `json:"path"`
	DebianRelease *string `json:"debianRelease"`
	SourcePackage *string `json:"sourcePackage"`
}

// InventorySBOMRef points at the SBOM of an image or a build.
type InventorySBOMRef struct {
	Kind   string `json:"kind"` // image | build
	Digest string `json:"digest"`
}

// InventoryCollectResult is the result of inventory.collect.
type InventoryCollectResult struct {
	CollectedAt string               `json:"collectedAt"`
	Components  []InventoryComponent `json:"components"`
	SBOMRefs    []InventorySBOMRef   `json:"sbomRefs"`
	Truncated   bool                 `json:"truncated"`
}

func init() {
	def[InventoryCollectArgs]("inventory.collect", Spec{Resource: func(a any) (string, string) {
		v := a.(InventoryCollectArgs)
		if v.Scope == "cell" {
			return "cell", v.Cell
		}
		return "node", ""
	}})
	readOnly["inventory.collect"] = true
}
