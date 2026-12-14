# WRHU Independent Audio Schedule Auditor

Standalone utility for **blindly** determining what programs actually aired on WRHU / HAWC / SPEV from recorded aircheck MP3 archives (or live Icecast/HLS streams) — without relying on a potentially inaccurate reference schedule.

## How It Works

1. **Audio Acquisition**:
   - **Offline Airchecks (`audit-aircheck`)**: Scans `<archive-dir>/<stream>/YYYY/MM/DD/HH/` (e.g. `/mnt/wrhu-logger`), automatically deduplicates redundant dual-encoder files (`stream1-1` vs `stream1-2`) by picking the largest complete file, and skips files modified in the last 90 seconds (still recording).
   - **Live Streams (`check-live`)**: Captures fixed-duration clips directly from Icecast/HLS URLs via `ffmpeg`.
2. **YAMNet Music-Skipping Pre-Filter (`--music-filter auto|yamnet|off`)**:
   - Runs a fast CPU ONNX AudioSet classifier (`mydubber-org/yamnet-onnx`, ~0.8s per hour) over the 16 kHz mono WAV before Whisper runs.
   - **Skips regular music** (both instrumental tracks and sung vocals) so song lyrics don't waste ASR time or bloat transcripts.
   - **Preserves promos and DJ talk-ups over background music beds**, tagging those segments with `(music bed)` for the LLM.
3. **Full-Hour Batched GPU Transcription (`--strategy full`, `--language auto`)**:
   - Runs `faster-whisper` (`large-v3-turbo` with `BatchedInferencePipeline` on GPU, Silero VAD `vad_filter=True`, and language auto-detection) over only the kept speech/promo clips, filters out common Whisper music-bed hallucinations, and optionally caches raw transcripts (`--cache-dir`).
4. **Blind Program Discovery, Promo Mining & Cross-Hour Reconstruction (Passes 1 & 2)**:
   - Pass 1 asks local Ollama (`gemma4:26b` by default) to identify **one or more** distinct programs heard in each hour strictly from the transcript and acoustic metrics — extracting exact spoken show names and catching mid-hour transitions. No reference schedule is shown to Pass 1.
   - **Promo Schedule Mining**: Every promo or sweeper (often over a `(music bed)`) is also mined into `promo_schedule_clues` with show name, mentioned days/times, and channel so you recover upcoming show schedule details without polluting what is currently airing.
   - Pass 2 stitches consecutive segments across hour boundaries into `reconstructed_schedule` and deduplicates `promo_schedule_clues` across hours.
5. **Optional Post-Hoc Schedule Diff (Pass 3 — `--compare-schedule`)**:
   - If you also pass `--compare-schedule <schedule.json>`, Pass 3 runs **only after** blind discovery completes and compares what actually aired against your `pi-encoder-scheduler` JSON export (or weekly JSON like `schedule_example.json`).

## Read-Only NAS Mount Setup (Linux)

Keep SMB credentials outside the repository in `/etc/smbcredentials/wrhu-logger` (`chmod 600`) and mount strictly read-only (`ro`):

```bash
sudo apt-get update && sudo apt-get install -y cifs-utils
sudo mkdir -p /etc/smbcredentials /mnt/wrhu-logger
sudo chmod 700 /etc/smbcredentials
# Create /etc/smbcredentials/wrhu-logger with:
# username=<nas-user>
# password=<nas-password>
sudo chmod 600 /etc/smbcredentials/wrhu-logger

# /etc/fstab entry:
# //100.106.237.87/Logger /mnt/wrhu-logger cifs ro,credentials=/etc/smbcredentials/wrhu-logger,vers=3.0,nofail,_netdev,iocharset=utf8 0 0
sudo mount /mnt/wrhu-logger
```

## Python Setup

```bash
python3 -m venv .venv
source .venv/bin/activate
pip install -r requirements.txt
```

## Usage Examples

### 1. Blind Independent Aircheck Audit (No Schedule Needed)
```bash
python audio_schedule_validator.py audit-aircheck \
  --tag WRHU \
  --date 2026-12-12 \
  --hours 13-15 \
  --cache-dir ./cache \
  --output-md blind_report.md \
  --output-json blind_report.json
```

### 2. Blind Discovery + Post-Hoc Schedule Comparison
Runs 100% blind first, then compares the reconstructed on-air schedule against a `pi-encoder-scheduler` JSON export (or `schedule_example.json`):

```bash
python audio_schedule_validator.py audit-aircheck \
  --tag WRHU \
  --date 2026-12-12 \
  --cache-dir ./cache \
  --compare-schedule schedule_example.json \
  --output-md audit_vs_schedule.md
```

### 3. Disable YAMNet Music Filter (Transcribe Everything)
```bash
python audio_schedule_validator.py audit-aircheck \
  --tag WRHU \
  --date 2026-12-12 \
  --music-filter off
```

### 4. Blind Live Stream Check
```bash
python audio_schedule_validator.py check-live \
  --tag WRHU \
  --duration 120
```
