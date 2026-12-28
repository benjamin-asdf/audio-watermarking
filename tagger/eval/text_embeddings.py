"""Text embeddings of every tag under several prompts -> work/text.npz. Needs `fetch_weights.py --text`
and the tokenizer files of the model repository. usage: text_embeddings.py <directory with tokenizer.json>"""
import sys
from pathlib import Path
import numpy as np
import torch
from safetensors.torch import load_file
from transformers import AutoTokenizer, ClapTextConfig, ClapTextModelWithProjection
sys.path.insert(0, str(Path(__file__).parent.parent))
from vocabulary import VOCABULARY

HERE = Path(__file__).parent.parent
PROMPTS = {
    "plain": {"genre": ["{}"], "mood": ["{}"], "instrument": ["{}"]},
    "spike": {"genre": ["A {} track"], "mood": ["{} music"], "instrument": ["Music featuring {}"]},
    "sound": {c: ["This is a sound of {}"] for c in VOCABULARY},
    "music": {"genre": ["{} music"], "mood": ["This music is {}"], "instrument": ["The sound of {} playing"]},
    "library": {"genre": ["Production music, genre: {}"], "mood": ["Production music, mood: {}"],
                "instrument": ["Instrumental music with {} as the lead instrument"]},
}


def text_model():
    model = ClapTextModelWithProjection(ClapTextConfig(projection_dim=512)).eval()
    missing, unexpected = model.load_state_dict(load_file(HERE / "models/clap-text.safetensors"), strict=False)
    if missing or set(unexpected) - {"text_model.embeddings.position_ids", "text_model.embeddings.token_type_ids"}:
        raise ValueError((missing, unexpected))
    return model


@torch.inference_mode()
def embed(model, tokenizer, texts):
    out = model(**tokenizer(texts, padding=True, return_tensors="pt")).text_embeds
    return torch.nn.functional.normalize(out, dim=1).numpy()


def main():
    model, tokenizer = text_model(), AutoTokenizer.from_pretrained(sys.argv[1])
    out = {}
    for prompt, templates in PROMPTS.items():
        for category, tags in VOCABULARY.items():
            phrases = [phrase or tag for tag, (phrase, _) in tags.items()]
            vectors = np.mean([embed(model, tokenizer, [t.format(p) for p in phrases]) for t in templates[category]], 0)
            out[f"{prompt}/{category}"] = vectors / np.linalg.norm(vectors, axis=1, keepdims=True)
    for category in VOCABULARY:
        mean = np.mean([out[f"{p}/{category}"] for p in PROMPTS], 0)
        out[f"all/{category}"] = mean / np.linalg.norm(mean, axis=1, keepdims=True)
    np.savez(HERE / "work/text.npz", **out)
    print({k: v.shape for k, v in out.items() if k.startswith("all")})


main()
