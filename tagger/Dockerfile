## Tagging service. Build after fetch_weights.py:  docker build -t earmark-tagger tagger
FROM python:3.11-slim-bookworm
WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir --no-deps --require-hashes -r requirements.txt
COPY models/clap-audio.safetensors models/
COPY service.py suggest.py clap_audio.py tempo_key.py tags.npz ./
USER nobody
ENV TAGGER_HOST=0.0.0.0 PYTHONUNBUFFERED=1 PYTHONDONTWRITEBYTECODE=1 MALLOC_ARENA_MAX=2 HF_HUB_OFFLINE=1 HOME=/tmp
EXPOSE 8107
CMD ["python", "service.py"]
