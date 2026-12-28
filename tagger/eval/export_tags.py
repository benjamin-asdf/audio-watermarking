"""Step 3: writes what is shipped: tags.npz for the service, tags.json for the server's GET /api/tags."""
import json
import numpy as np
from tag_data import HERE
from vocabulary import VOCABULARY

selection = np.load(HERE / "work/selection.npz")
out = {k: v.astype(np.float32) if v.dtype == np.float64 else v for k, v in selection.items()}
out |= {f"{c}/names": np.array(list(tags)) for c, tags in VOCABULARY.items()}
np.savez(HERE / "tags.npz", **out)
(HERE.parent / "server/resources/tags.json").write_text(json.dumps({c: list(t) for c, t in VOCABULARY.items()}, indent=1) + "\n")
print({k: v.shape for k, v in out.items()})
