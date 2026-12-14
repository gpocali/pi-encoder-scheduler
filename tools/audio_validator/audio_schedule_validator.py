#!/usr/bin/env python3
"""
Standalone WRHU Independent Audio Schedule Auditor.

Independently discovers what programs actually aired on WRHU / HAWC / SPEV
streams strictly from recorded aircheck MP3 archives (e.g. /mnt/wrhu-logger)
or live Icecast/HLS audio streams using YAMNet speech-over-music filtering,
full-hour batched Whisper ASR (Silero VAD + language auto-detection), and
local Ollama LLM analysis.

Regular music (instrumental and sung vocals) is skipped before Whisper runs,
while DJ talk-ups and station promos over background music beds are preserved
and mined for upcoming show/time schedule clues.
"""

from __future__ import annotations

import argparse
import concurrent.futures
import csv
import ctypes
import datetime as dt
import glob
import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile
import time
import wave
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Optional
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError


class _USEasternFallback(dt.tzinfo):
    """US Eastern (EST/EDT) tzinfo fallback when system tzdata is unavailable."""

    @staticmethod
    def _nth_sunday(year: int, month: int, n: int) -> dt.datetime:
        first = dt.datetime(year, month, 1)
        offset = (6 - first.weekday()) % 7
        return first + dt.timedelta(days=offset + 7 * (n - 1), hours=2)

    def _is_dst(self, d: Optional[dt.datetime]) -> bool:
        if d is None:
            return False
        naive = d.replace(tzinfo=None)
        dst_start = self._nth_sunday(naive.year, 3, 2)
        dst_end = self._nth_sunday(naive.year, 11, 1)
        return dst_start <= naive < dst_end

    def utcoffset(self, d: Optional[dt.datetime]) -> dt.timedelta:
        return dt.timedelta(hours=-4 if self._is_dst(d) else -5)

    def dst(self, d: Optional[dt.datetime]) -> dt.timedelta:
        return dt.timedelta(hours=1 if self._is_dst(d) else 0)

    def tzname(self, d: Optional[dt.datetime]) -> str:
        return "EDT" if self._is_dst(d) else "EST"


def get_timezone(name: str) -> dt.tzinfo:
    """Return ZoneInfo(name), falling back to US Eastern on Windows without tzdata."""
    try:
        return ZoneInfo(name)
    except ZoneInfoNotFoundError:
        if name in ("America/New_York", "US/Eastern"):
            return _USEasternFallback()
        if name == "UTC":
            return dt.timezone.utc
        raise


STATION_TZ = get_timezone("America/New_York")
UTC_TZ = dt.timezone.utc

TZ_OFFSETS = {
    "EST": dt.timezone(dt.timedelta(hours=-5)),
    "EDT": dt.timezone(dt.timedelta(hours=-4)),
    "UTC": UTC_TZ,
    "GMT": UTC_TZ,
}

STREAM_TO_TAG = {
    "stream1": "WRHU",
    "stream2": "HAWC",
    "stream3": "SPEV",
}

TAG_TO_STREAM = {v: k for k, v in STREAM_TO_TAG.items()}

DEFAULT_LIVE_URLS = {
    "WRHU": "https://icecast01.streamwrhu.net/stream1-low.mp3",
    "HAWC": "https://icecast01.streamwrhu.net/stream2-low.mp3",
    "SPEV": "https://icecast01.streamwrhu.net/stream3-low.mp3",
}

AIRCHECK_NAME_RE = re.compile(
    r"^(?P<mount>.+?)_(?P<date>\d{4}-\d{2}-\d{2})_(?P<time>\d{2}-\d{2}-\d{2})_"
    r"(?P<tz>[A-Z]{2,5})\.(?P<ext>mp3|ogg|m4a|flac)$",
    re.IGNORECASE,
)

SILENCE_DUR_RE = re.compile(r"silence_duration:\s*([0-9]+(?:\.[0-9]+)?)")
SILENCE_END_RE = re.compile(
    r"silence_end:\s*([0-9]+(?:\.[0-9]+)?)\s*\|\s*silence_duration:\s*([0-9]+(?:\.[0-9]+)?)"
)
SILENCE_START_RE = re.compile(r"silence_start:\s*([0-9]+(?:\.[0-9]+)?)")

DAY_NAME_TO_INDEX = {
    "mon": 0, "monday": 0,
    "tue": 1, "tuesday": 1,
    "wed": 2, "wednesday": 2,
    "thu": 3, "thursday": 3,
    "fri": 4, "friday": 4,
    "sat": 5, "saturday": 5,
    "sun": 6, "sunday": 6,
}

HALLUCINATION_SUBSTRINGS = (
    "sous-titrage",
    "thank you for watching",
    "thanks for watching",
    "please subscribe",
    "amara.org",
    "mbc 뉴스",
    "subtitles by",
    "captioned by",
    "sottotitoli",
    "продолжение следует",
)

PUNCT_ONLY_RE = re.compile(r"^[\W_♪♫•·…\-–—.,!?;:'\"()\[\]\s]+$")

VALID_CONTENT_TYPES = {
    "live_dj_music",
    "talk_news",
    "sports_live",
    "cultural_ethnic",
    "syndicated_recorded",
    "automated_music",
    "psa_underwriting",
    "dead_air",
    "unknown",
}

VALID_PROMO_TYPES = {
    "recurring_show",
    "sports_game",
    "one_off_event",
    "current_show_liner",
}

VALID_COMPARISON_STATUSES = {
    "match",
    "mismatch",
    "boundary_drift",
    "unscheduled_on_air",
    "unnamed_on_air",
}


@dataclass
class AircheckFile:
    """Metadata parsed from a recorded logger audio file."""

    path: Path
    mount: str
    stream_key: str
    tag: str
    start_local: dt.datetime
    start_utc: dt.datetime
    tz_abbr: str
    size_bytes: int
    mtime: float


@dataclass
class ScheduleEvent:
    """Normalized scheduled event segment in UTC."""

    event_name: str
    tag: str
    start_utc: dt.datetime
    end_utc: dt.datetime
    priority: int = 0
    host: str = ""
    show_type: str = ""
    aliases: list[str] = field(default_factory=list)


def preload_cuda_libs() -> None:
    """Preload pip-installed NVIDIA cuBLAS/cuDNN shared libraries if present."""
    if sys.platform != "linux":
        return
    patterns = [
        "nvidia/cublas/lib/libcublas*.so*",
        "nvidia/cudnn/lib/libcudnn*.so*",
    ]
    for base in sys.path:
        if not base or not os.path.isdir(base):
            continue
        for pattern in patterns:
            for lib_path in sorted(glob.glob(os.path.join(base, pattern))):
                try:
                    ctypes.CDLL(lib_path, mode=ctypes.RTLD_GLOBAL)
                except OSError:
                    pass


def normalize_stream_key(mount: str) -> str:
    """Map encoder mount names like 'stream1-1' or 'stream1' to 'stream1'."""
    lower = mount.lower()
    m = re.match(r"^(stream\d+)(?:[-_]\d+)?$", lower)
    if m:
        return m.group(1)
    return lower


def parse_aircheck_filename(
    file_path: Path,
    size_bytes: Optional[int] = None,
    mtime: Optional[float] = None,
) -> Optional[AircheckFile]:
    """Parse logger filename `<mount>_YYYY-MM-DD_HH-MM-SS_TZ.ext` into AircheckFile."""
    match = AIRCHECK_NAME_RE.match(file_path.name)
    if not match:
        return None

    mount = match.group("mount")
    stream_key = normalize_stream_key(mount)
    tag = STREAM_TO_TAG.get(stream_key, stream_key.upper())
    tz_abbr = match.group("tz").upper()

    naive_dt = dt.datetime.strptime(
        f"{match.group('date')} {match.group('time')}",
        "%Y-%m-%d %H-%M-%S",
    )
    if tz_abbr in TZ_OFFSETS:
        aware_dt = naive_dt.replace(tzinfo=TZ_OFFSETS[tz_abbr])
        start_local = aware_dt.astimezone(STATION_TZ)
    else:
        start_local = naive_dt.replace(tzinfo=STATION_TZ)

    start_utc = start_local.astimezone(UTC_TZ)

    if size_bytes is None or mtime is None:
        st = file_path.stat()
        size_bytes = st.st_size
        mtime = st.st_mtime

    return AircheckFile(
        path=file_path,
        mount=mount,
        stream_key=stream_key,
        tag=tag,
        start_local=start_local,
        start_utc=start_utc,
        tz_abbr=tz_abbr,
        size_bytes=size_bytes,
        mtime=mtime,
    )


def _uncovered_duration(start_s: float, end_s: float, covered: list[tuple[float, float]]) -> float:
    """Return how many seconds of [start_s, end_s] are not covered by merged intervals."""
    remaining = max(0.0, end_s - start_s)
    if remaining <= 0.0:
        return 0.0
    for cs, ce in covered:
        if ce <= start_s:
            continue
        if cs >= end_s:
            break
        remaining -= min(end_s, ce) - max(start_s, cs)
    return max(0.0, remaining)


def deduplicate_airchecks(
    entries: list[AircheckFile],
    now_ts: Optional[float] = None,
    min_age_seconds: int = 90,
    cluster_seconds: int = 120,
    min_size_bytes: int = 250_000,
    min_uncovered_seconds: float = 120.0,
) -> list[AircheckFile]:
    """
    Skip in-progress or tiny crash-loop files and greedily cover each hour.

    Picks the largest recordings first per stream so dual redundant encoders and
    mid-hour restart storms collapse into non-overlapping coverage.
    """
    _ = cluster_seconds  # Retained for backwards signature compatibility.
    if now_ts is None:
        now_ts = time.time()

    complete = [
        item
        for item in entries
        if item.size_bytes >= min_size_bytes and (now_ts - item.mtime) >= min_age_seconds
    ]
    if not complete:
        return []

    by_stream: dict[str, list[AircheckFile]] = {}
    for item in complete:
        by_stream.setdefault(item.stream_key, []).append(item)

    winners: list[AircheckFile] = []
    for sk, sk_items in by_stream.items():
        # Largest/most complete files first; break ties by start time then filename.
        sk_items.sort(key=lambda x: (-x.size_bytes, x.start_utc, x.path.name))
        covered: list[tuple[float, float]] = []

        for item in sk_items:
            cand_s = item.start_utc.timestamp()
            est_dur = min(3600.0, max(60.0, item.size_bytes / 16000.0))
            cand_e = cand_s + est_dur
            uncovered = _uncovered_duration(cand_s, cand_e, covered)
            if uncovered >= min_uncovered_seconds or (
                est_dur < min_uncovered_seconds and uncovered >= 0.8 * est_dur
            ):
                winners.append(item)
                covered = _merge_raw_ranges(covered + [(cand_s, cand_e)], gap_sec=0.0)

    winners.sort(key=lambda x: (x.start_utc, x.tag))
    return winners


def parse_hour_filter(hours_spec: Optional[str]) -> Optional[set[int]]:
    """Parse hour specifications like '14', '13-15', or '9,13,14' into a set of ints."""
    if not hours_spec:
        return None
    hours: set[int] = set()
    for part in hours_spec.split(","):
        part = part.strip()
        if not part:
            continue
        if "-" in part:
            start_s, end_s = part.split("-", 1)
            start_h, end_h = int(start_s), int(end_s)
            if not (0 <= start_h <= 23 and 0 <= end_h <= 23 and start_h <= end_h):
                raise ValueError(f"Invalid hour range: {part}")
            hours.update(range(start_h, end_h + 1))
        else:
            h = int(part)
            if not (0 <= h <= 23):
                raise ValueError(f"Invalid hour: {part}")
            hours.add(h)
    return hours


def discover_airchecks(
    archive_dir: Path,
    tags: list[str],
    start_local: dt.datetime,
    end_local: dt.datetime,
    hour_filter: Optional[set[int]] = None,
) -> list[AircheckFile]:
    """Scan `<archive_dir>/<stream>/YYYY/MM/DD/HH/` for matching airchecks."""
    found: list[AircheckFile] = []
    start_utc = start_local.astimezone(UTC_TZ)
    end_utc = end_local.astimezone(UTC_TZ)

    cur_date = start_local.date()
    end_date = end_local.date()
    stream_keys = [TAG_TO_STREAM.get(t.upper(), t.lower()) for t in tags]

    while cur_date <= end_date:
        date_sub = f"{cur_date.year:04d}/{cur_date.month:02d}/{cur_date.day:02d}"
        for sk in stream_keys:
            day_dir = archive_dir / sk / date_sub
            if not day_dir.is_dir():
                continue
            for hour_dir in sorted(day_dir.iterdir()):
                if not hour_dir.is_dir():
                    continue
                if hour_filter is not None and hour_dir.name.isdigit():
                    if int(hour_dir.name) not in hour_filter:
                        continue
                for candidate in sorted(hour_dir.iterdir()):
                    if not candidate.is_file():
                        continue
                    parsed = parse_aircheck_filename(candidate)
                    if not parsed:
                        continue
                    if hour_filter is not None and parsed.start_local.hour not in hour_filter:
                        continue
                    if start_utc <= parsed.start_utc < end_utc:
                        found.append(parsed)
        cur_date += dt.timedelta(days=1)

    return deduplicate_airchecks(found)


def parse_tag_map(spec: str) -> dict[int, str]:
    """Parse '1:WRHU,2:HAWC,3:SPEV' into {1: 'WRHU', ...}."""
    mapping: dict[int, str] = {}
    for item in spec.split(","):
        item = item.strip()
        if not item:
            continue
        k, v = item.split(":", 1)
        mapping[int(k.strip())] = v.strip().upper()
    return mapping


def _parse_utc_timestamp(value: str) -> dt.datetime:
    """Parse UTC timestamp strings from pi-encoder-scheduler JSON."""
    cleaned = value.strip()
    if cleaned.endswith("Z"):
        cleaned = cleaned[:-1] + "+00:00"
    parsed = dt.datetime.fromisoformat(cleaned)
    if parsed.tzinfo is None:
        return parsed.replace(tzinfo=UTC_TZ)
    return parsed.astimezone(UTC_TZ)


def resolve_priority_segments(events: list[ScheduleEvent]) -> list[ScheduleEvent]:
    """
    Resolve overlapping events per tag by highest priority, then earliest start.

    Matches the preemption model of ScheduleLogic.php so lower-priority recurring
    or overlapping shows are trimmed/split around higher-priority events.
    """
    by_tag: dict[str, list[ScheduleEvent]] = {}
    for ev in events:
        by_tag.setdefault(ev.tag.upper(), []).append(ev)

    resolved: list[ScheduleEvent] = []
    for tag, tag_events in by_tag.items():
        tag_events.sort(key=lambda e: (-e.priority, e.start_utc, e.event_name))
        occupied: list[tuple[dt.datetime, dt.datetime]] = []

        for ev in tag_events:
            free_windows = [(ev.start_utc, ev.end_utc)]
            for occ_start, occ_end in occupied:
                next_windows: list[tuple[dt.datetime, dt.datetime]] = []
                for w_start, w_end in free_windows:
                    if occ_end <= w_start or occ_start >= w_end:
                        next_windows.append((w_start, w_end))
                    else:
                        if w_start < occ_start:
                            next_windows.append((w_start, occ_start))
                        if occ_end < w_end:
                            next_windows.append((occ_end, w_end))
                free_windows = next_windows
                if not free_windows:
                    break

            for w_start, w_end in free_windows:
                if w_end > w_start:
                    occupied.append((w_start, w_end))
                    resolved.append(
                        ScheduleEvent(
                            event_name=ev.event_name,
                            tag=tag,
                            start_utc=w_start,
                            end_utc=w_end,
                            priority=ev.priority,
                            host=ev.host,
                            show_type=ev.show_type,
                            aliases=list(ev.aliases),
                        )
                    )

    resolved.sort(key=lambda e: (e.tag, e.start_utc))
    return resolved


def load_schedule(
    schedule_path: Path,
    tag_map: dict[int, str],
    window_start_utc: dt.datetime,
    window_end_utc: dt.datetime,
) -> tuple[list[ScheduleEvent], list[dict[str, Any]]]:
    """
    Load either a pi-encoder-scheduler JSON export array or a local weekly JSON.

    Returns (resolved_events, roster_entries).
    """
    raw = json.loads(schedule_path.read_text(encoding="utf-8"))
    raw_events: list[ScheduleEvent] = []
    roster: list[dict[str, Any]] = []

    if isinstance(raw, list):
        for item in raw:
            name = str(item.get("event_name") or "").strip()
            if not name:
                continue
            start_utc = _parse_utc_timestamp(item["start_time"])
            end_utc = _parse_utc_timestamp(item["end_time"])
            if end_utc <= start_utc:
                continue
            priority = int(item.get("priority", 0))
            tag_ids = item.get("tag_ids") or []
            if not tag_ids and "tag_id" in item and item["tag_id"] is not None:
                tag_ids = [item["tag_id"]]
            for tid in tag_ids:
                tag_name = tag_map.get(int(tid), f"TAG_{tid}")
                raw_events.append(
                    ScheduleEvent(
                        event_name=name,
                        tag=tag_name,
                        start_utc=start_utc,
                        end_utc=end_utc,
                        priority=priority,
                    )
                )
            roster.append({"name": name})
        return resolve_priority_segments(raw_events), roster

    if isinstance(raw, dict) and "shows" in raw:
        tz = get_timezone(raw.get("timezone", "America/New_York"))
        expand_start_local = (window_start_utc - dt.timedelta(days=1)).astimezone(tz).date()
        expand_end_local = (window_end_utc + dt.timedelta(days=1)).astimezone(tz).date()

        for show in raw["shows"]:
            name = str(show.get("name") or show.get("event_name") or "").strip()
            if not name:
                continue
            tag = str(show.get("tag") or "WRHU").upper()
            priority = int(show.get("priority", 0))
            host = str(show.get("host") or "")
            show_type = str(show.get("type") or "")
            aliases = [str(a) for a in (show.get("aliases") or [])]

            roster.append(
                {
                    "name": name,
                    "host": host,
                    "tag": tag,
                    "type": show_type,
                    "aliases": aliases,
                }
            )

            if show.get("start_time") and show.get("end_time"):
                start_utc = _parse_utc_timestamp(show["start_time"])
                end_utc = _parse_utc_timestamp(show["end_time"])
                if end_utc > start_utc:
                    raw_events.append(
                        ScheduleEvent(
                            event_name=name,
                            tag=tag,
                            start_utc=start_utc,
                            end_utc=end_utc,
                            priority=priority,
                            host=host,
                            show_type=show_type,
                            aliases=aliases,
                        )
                    )
                continue

            days_spec = [DAY_NAME_TO_INDEX[d.strip().lower()] for d in (show.get("days") or [])]
            start_str = show.get("start")
            end_str = show.get("end")
            if not days_spec or not start_str or not end_str:
                continue
            sh, sm = (int(x) for x in start_str.split(":")[:2])
            eh, em = (int(x) for x in end_str.split(":")[:2])

            cur_d = expand_start_local
            while cur_d <= expand_end_local:
                if cur_d.weekday() in days_spec:
                    st_local = dt.datetime(cur_d.year, cur_d.month, cur_d.day, sh, sm, tzinfo=tz)
                    end_d = cur_d if (eh, em) > (sh, sm) else (cur_d + dt.timedelta(days=1))
                    en_local = dt.datetime(end_d.year, end_d.month, end_d.day, eh, em, tzinfo=tz)
                    raw_events.append(
                        ScheduleEvent(
                            event_name=name,
                            tag=tag,
                            start_utc=st_local.astimezone(UTC_TZ),
                            end_utc=en_local.astimezone(UTC_TZ),
                            priority=priority,
                            host=host,
                            show_type=show_type,
                            aliases=aliases,
                        )
                    )
                cur_d += dt.timedelta(days=1)

        return resolve_priority_segments(raw_events), roster

    raise ValueError(f"Unsupported schedule format in {schedule_path}")


def load_roster(roster_path: Path) -> list[dict[str, Any]]:
    """Load an optional show roster JSON file (only used when --hint-roster is passed)."""
    raw = json.loads(roster_path.read_text(encoding="utf-8"))
    if isinstance(raw, dict) and "shows" in raw:
        raw = raw["shows"]
    if not isinstance(raw, list):
        raise ValueError(f"Roster JSON must be a list or {{\"shows\": [...]}}: {roster_path}")
    out: list[dict[str, Any]] = []
    for item in raw:
        if isinstance(item, str):
            out.append({"name": item})
        elif isinstance(item, dict) and (item.get("name") or item.get("event_name")):
            out.append(
                {
                    "name": item.get("name") or item.get("event_name"),
                    "host": item.get("host", ""),
                    "tag": str(item.get("tag", "")).upper(),
                    "type": item.get("type", ""),
                    "aliases": item.get("aliases", []),
                }
            )
    return out


def find_schedule_context(
    slot_start_utc: dt.datetime,
    slot_end_utc: dt.datetime,
    tag: str,
    events: list[ScheduleEvent],
) -> dict[str, Any]:
    """Find scheduled event(s) overlapping the audio slot plus adjacent events."""
    tag_upper = tag.upper()
    tag_events = [e for e in events if e.tag.upper() == tag_upper]
    overlapping = [
        e for e in tag_events if e.start_utc < slot_end_utc and e.end_utc > slot_start_utc
    ]
    overlapping.sort(key=lambda e: (e.start_utc, -e.priority))

    prev_candidates = [e for e in tag_events if e.end_utc <= slot_start_utc]
    prev_ev = max(prev_candidates, key=lambda e: e.end_utc) if prev_candidates else None

    next_candidates = [e for e in tag_events if e.start_utc >= slot_end_utc]
    next_ev = min(next_candidates, key=lambda e: e.start_utc) if next_candidates else None

    def _fmt(ev: Optional[ScheduleEvent]) -> Optional[dict[str, Any]]:
        if ev is None:
            return None
        return {
            "event_name": ev.event_name,
            "start_local": ev.start_utc.astimezone(STATION_TZ).strftime("%Y-%m-%d %H:%M %Z"),
            "end_local": ev.end_utc.astimezone(STATION_TZ).strftime("%Y-%m-%d %H:%M %Z"),
            "priority": ev.priority,
            "host": ev.host,
            "type": ev.show_type,
            "aliases": ev.aliases,
        }

    return {
        "scheduled": [_fmt(e) for e in overlapping],
        "previous": _fmt(prev_ev),
        "next": _fmt(next_ev),
    }


def probe_duration_seconds(audio_path: Path) -> float:
    """Return media duration in seconds using ffprobe."""
    cmd = [
        "ffprobe",
        "-v", "error",
        "-show_entries", "format=duration",
        "-of", "default=noprint_wrappers=1:nokey=1",
        str(audio_path),
    ]
    proc = subprocess.run(cmd, capture_output=True, text=True, check=True)
    return max(0.0, float(proc.stdout.strip()))


def compute_analysis_windows(
    duration_sec: float,
    strategy: str = "full",
) -> tuple[list[tuple[float, float]], list[tuple[float, float]]]:
    """
    Compute (primary_windows, fallback_windows) in seconds for an audio file.

    'full' transcribes the entire file in one pass (fast with YAMNet + GPU batched ASR).
    'smart' samples top/mid/end transitions first with middle fallbacks.
    """
    if duration_sec <= 0:
        return ([], [])
    if strategy == "full" or duration_sec <= 720.0:
        return ([(0.0, duration_sec)], [])

    def _clamp(pairs: list[tuple[float, float]]) -> list[tuple[float, float]]:
        clamped: list[tuple[float, float]] = []
        for s, e in pairs:
            if s >= duration_sec:
                continue
            cs = max(0.0, s)
            ce = min(duration_sec, e)
            if ce - cs >= 5.0:
                clamped.append((cs, ce))
        return clamped

    primary = _clamp([(0.0, 360.0), (1680.0, 1920.0), (3300.0, 3600.0)])
    fallback = _clamp([(720.0, 1080.0), (2400.0, 2760.0)])
    return (primary, fallback)


def parse_silencedetect_stderr(stderr_text: str, window_duration: float) -> float:
    """Sum total silence seconds from ffmpeg silencedetect stderr output."""
    total_silence = 0.0
    open_start: Optional[float] = None

    for line in stderr_text.splitlines():
        if "silence_end:" in line:
            m = SILENCE_END_RE.search(line)
            if m:
                total_silence += float(m.group(2))
                open_start = None
                continue
            m_dur = SILENCE_DUR_RE.search(line)
            if m_dur:
                total_silence += float(m_dur.group(1))
                open_start = None
        elif "silence_start:" in line:
            m_start = SILENCE_START_RE.search(line)
            if m_start:
                open_start = float(m_start.group(1))

    if open_start is not None and window_duration > open_start:
        total_silence += window_duration - open_start

    return min(window_duration, max(0.0, total_silence))


def extract_wav_and_silence(
    audio_path: Path,
    start_sec: float,
    end_sec: float,
    out_wav: Path,
    full_file: bool = False,
) -> float:
    """Extract 16 kHz mono WAV slice (or full file) and return silence seconds."""
    dur = max(0.1, end_sec - start_sec)
    cmd = ["ffmpeg", "-y", "-nostdin", "-hide_banner", "-loglevel", "info"]
    if not full_file:
        cmd.extend(["-ss", f"{start_sec:.3f}", "-t", f"{dur:.3f}"])
    cmd.extend([
        "-i", str(audio_path),
        "-vn",
        "-ac", "1",
        "-ar", "16000",
        "-af", "silencedetect=noise=-45dB:d=3",
        str(out_wav),
    ])
    proc = subprocess.run(cmd, capture_output=True, text=True, check=True)
    return parse_silencedetect_stderr(proc.stderr, dur)


def format_mmss(seconds: float) -> str:
    """Format seconds as MM:SS."""
    total = max(0, int(round(seconds)))
    return f"{total // 60:02d}:{total % 60:02d}"


def parse_mmss(mmss: Any, default_sec: float = 0.0) -> float:
    """Parse 'MM:SS' or 'HH:MM:SS' or numeric seconds into float seconds."""
    if mmss is None:
        return default_sec
    if isinstance(mmss, (int, float)):
        return max(0.0, float(mmss))
    text = str(mmss).strip()
    if not text:
        return default_sec
    parts = text.split(":")
    try:
        if len(parts) == 2:
            return max(0.0, int(parts[0]) * 60 + float(parts[1]))
        if len(parts) == 3:
            return max(0.0, int(parts[0]) * 3600 + int(parts[1]) * 60 + float(parts[2]))
        return max(0.0, float(text))
    except ValueError:
        return default_sec


def load_wav_float32(wav_path: Path) -> Any:
    """Load a 16 kHz mono 16-bit PCM WAV file into a float32 numpy array."""
    import numpy as np

    with wave.open(str(wav_path), "rb") as wf:
        raw = wf.readframes(wf.getnframes())
    return np.frombuffer(raw, dtype=np.int16).astype(np.float32) / 32768.0


def compute_speech_intervals_from_scores(
    scores: Any,
    class_indices: dict[str, int],
    chunk_offset_sec: float = 0.0,
    chunk_duration_sec: Optional[float] = None,
    hop_sec: float = 0.48,
    window_sec: float = 0.96,
    speech_threshold: float = 0.25,
) -> tuple[list[dict[str, Any]], dict[str, float]]:
    """
    Identify speech/promo frames from YAMNet AudioSet class scores.

    Keeps spoken word and speech-over-music-bed (promos, sweepers, DJ talk-ups)
    while filtering out regular instrumental music and sung vocals.
    """
    n_frames = len(scores)
    if n_frames == 0:
        return [], {
            "music_only_seconds": 0.0,
            "speech_over_music_seconds": 0.0,
            "crowd_seconds": 0.0,
        }

    total_dur = (
        float(chunk_duration_sec)
        if chunk_duration_sec is not None
        else (n_frames * hop_sec + max(0.0, window_sec - hop_sec))
    )
    chunk_end = chunk_offset_sec + total_dur

    def _col(key: str, row: Any) -> float:
        idx = class_indices.get(key, -1)
        if idx is None or idx < 0:
            return 0.0
        return float(row[idx])

    intervals: list[dict[str, Any]] = []
    music_only_seconds = 0.0
    speech_over_music_seconds = 0.0
    crowd_seconds = 0.0

    for i in range(n_frames):
        row = scores[i]
        speech_prob = max(_col("speech", row), _col("narration", row), _col("conversation", row))
        music_prob = _col("music", row)
        singing_prob = _col("singing", row)
        crowd_prob = max(_col("cheering", row), _col("crowd", row))

        start = chunk_offset_sec + i * hop_sec
        if start >= chunk_end:
            break
        end = min(chunk_end, start + window_sec)
        frame_dur = min(hop_sec, max(0.0, chunk_end - start))

        is_singing_over_music = (
            singing_prob > speech_prob and music_prob > 0.50 and speech_prob < 0.45
        )
        keep = (speech_prob >= speech_threshold) and not is_singing_over_music
        music_bed = music_prob >= 0.30
        crowd = crowd_prob >= 0.25

        if keep:
            intervals.append({"start": start, "end": end, "music_bed": music_bed})
            if music_bed:
                speech_over_music_seconds += frame_dur
        elif music_prob >= 0.30 or singing_prob >= 0.30:
            music_only_seconds += frame_dur

        if crowd:
            crowd_seconds += frame_dur

    return intervals, {
        "music_only_seconds": music_only_seconds,
        "speech_over_music_seconds": speech_over_music_seconds,
        "crowd_seconds": crowd_seconds,
    }


def merge_speech_intervals(
    intervals: list[dict[str, Any]],
    duration_sec: float,
    pad_sec: float = 2.0,
    merge_gap_sec: float = 4.0,
    min_clip_sec: float = 1.0,
) -> list[dict[str, Any]]:
    """
    Pad, merge adjacent kept speech intervals, and drop tiny isolated blips.
    """
    if not intervals or duration_sec <= 0:
        return []

    padded: list[tuple[float, float, bool]] = []
    for item in intervals:
        ps = max(0.0, float(item["start"]) - pad_sec)
        pe = min(duration_sec, float(item["end"]) + pad_sec)
        if pe > ps:
            padded.append((ps, pe, bool(item.get("music_bed", False))))

    if not padded:
        return []

    padded.sort(key=lambda x: (x[0], x[1]))

    merged: list[dict[str, Any]] = []
    cur_s, cur_e, cur_mb = padded[0]
    total_frames = 1
    mb_frames = 1 if cur_mb else 0

    for ps, pe, mb in padded[1:]:
        if ps <= cur_e + merge_gap_sec:
            cur_e = max(cur_e, pe)
            total_frames += 1
            if mb:
                mb_frames += 1
        else:
            if (cur_e - cur_s) >= min_clip_sec:
                merged.append(
                    {
                        "start": round(cur_s, 3),
                        "end": round(cur_e, 3),
                        "music_bed": (mb_frames / total_frames) >= 0.25,
                    }
                )
            cur_s, cur_e = ps, pe
            total_frames = 1
            mb_frames = 1 if mb else 0

    if (cur_e - cur_s) >= min_clip_sec:
        merged.append(
            {
                "start": round(cur_s, 3),
                "end": round(cur_e, 3),
                "music_bed": (mb_frames / total_frames) >= 0.25,
            }
        )

    return merged


def _merge_raw_ranges(ranges: list[tuple[float, float]], gap_sec: float = 1.0) -> list[tuple[float, float]]:
    """Merge overlapping or nearly adjacent (start, end) ranges."""
    if not ranges:
        return []
    ordered = sorted(ranges)
    out = [ordered[0]]
    for s, e in ordered[1:]:
        ps, pe = out[-1]
        if s <= pe + gap_sec:
            out[-1] = (ps, max(pe, e))
        else:
            out.append((s, e))
    return out


class YamnetMusicFilter:
    """Fast CPU ONNX YAMNet classifier to skip regular music while keeping promos."""

    SAMPLE_RATE = 16000
    MIN_SAMPLES = 15600  # 0.975s minimum required by YAMNet STFT patcher
    CHUNK_SECONDS = 60

    def __init__(self, repo_id: str = "mydubber-org/yamnet-onnx") -> None:
        import onnxruntime as ort
        from huggingface_hub import hf_hub_download

        model_path = hf_hub_download(repo_id, "yamnet.onnx")
        csv_path = hf_hub_download(repo_id, "yamnet_class_map.csv")
        with open(csv_path, encoding="utf-8") as f:
            classes = [row["display_name"] for row in csv.DictReader(f)]

        def _idx(name: str) -> int:
            return classes.index(name) if name in classes else -1

        self.class_indices = {
            "speech": _idx("Speech"),
            "narration": _idx("Narration, monologue"),
            "conversation": _idx("Conversation"),
            "music": _idx("Music"),
            "singing": _idx("Singing"),
            "cheering": _idx("Cheering"),
            "crowd": _idx("Crowd"),
        }
        self.session = ort.InferenceSession(model_path, providers=["CPUExecutionProvider"])
        self.input_name = self.session.get_inputs()[0].name

    def filter_pcm(
        self,
        pcm_float32: Any,
        sample_rate: int = 16000,
    ) -> tuple[list[dict[str, Any]], dict[str, Any]]:
        """Analyze 16 kHz float32 PCM and return kept speech/promo clips + summary."""
        import numpy as np

        t0 = time.monotonic()
        total_samples = len(pcm_float32)
        duration_sec = total_samples / float(sample_rate)
        chunk_samples = self.CHUNK_SECONDS * sample_rate

        all_intervals: list[dict[str, Any]] = []
        music_only_sec = 0.0
        speech_over_music_sec = 0.0
        crowd_sec = 0.0

        for off in range(0, total_samples, chunk_samples):
            chunk = pcm_float32[off : off + chunk_samples]
            if len(chunk) == 0:
                continue
            chunk_dur = len(chunk) / float(sample_rate)
            if len(chunk) < self.MIN_SAMPLES:
                pad = np.zeros(self.MIN_SAMPLES - len(chunk), dtype=np.float32)
                chunk = np.concatenate([chunk, pad])

            scores = self.session.run(None, {self.input_name: chunk})[0]
            ivs, totals = compute_speech_intervals_from_scores(
                scores,
                self.class_indices,
                chunk_offset_sec=off / float(sample_rate),
                chunk_duration_sec=chunk_dur,
            )
            all_intervals.extend(ivs)
            music_only_sec += totals["music_only_seconds"]
            speech_over_music_sec += totals["speech_over_music_seconds"]
            crowd_sec += totals["crowd_seconds"]

        merged_clips = merge_speech_intervals(all_intervals, duration_sec)
        music_bed_ranges = _merge_raw_ranges(
            [(iv["start"], iv["end"]) for iv in all_intervals if iv.get("music_bed")]
        )
        speech_kept_sec = sum(c["end"] - c["start"] for c in merged_clips)
        music_skipped_sec = max(0.0, duration_sec - speech_kept_sec)
        yamnet_elapsed = time.monotonic() - t0

        summary = {
            "yamnet_seconds": yamnet_elapsed,
            "speech_kept_seconds": round(speech_kept_sec, 1),
            "music_skipped_seconds": round(music_skipped_sec, 1),
            "music_ratio": round(music_only_sec / duration_sec, 3) if duration_sec > 0 else 0.0,
            "speech_over_music_seconds": round(speech_over_music_sec, 1),
            "crowd_seconds": round(crowd_sec, 1),
            "music_bed_ranges": music_bed_ranges,
        }
        return merged_clips, summary


def build_music_filter(mode: str, yamnet_repo: str) -> Optional[YamnetMusicFilter]:
    """Initialize YamnetMusicFilter according to --music-filter mode."""
    if mode == "off":
        return None
    try:
        return YamnetMusicFilter(repo_id=yamnet_repo)
    except Exception as exc:
        if mode == "yamnet":
            raise RuntimeError(f"Failed to initialize YAMNet music filter: {exc}") from exc
        print(f"[warn] YAMNet music filter unavailable ({exc}); falling back to Whisper VAD only.", file=sys.stderr)
        return None


def is_whisper_hallucination(text: str) -> bool:
    """Return True if a Whisper segment matches known music-bed hallucinations."""
    cleaned = text.strip()
    if not cleaned:
        return True
    if PUNCT_ONLY_RE.match(cleaned):
        return True
    lower = cleaned.lower()
    if any(sub in lower for sub in HALLUCINATION_SUBSTRINGS):
        return True
    return False


def filter_whisper_hallucinations(segments: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """Filter hallucinated subtitle/outro artifacts out of transcript segment dicts."""
    return [seg for seg in segments if not is_whisper_hallucination(str(seg.get("text", "")))]


def _cache_file_path(
    cache_dir: Path,
    audio_path: Path,
    size_bytes: int,
    strategy: str,
    whisper_model_name: str,
    language: Optional[str],
    music_filter_mode: str = "yamnet",
) -> Path:
    """Compute deterministic cache JSON path for an aircheck transcription."""
    lang_key = language or "auto"
    raw_key = f"{audio_path.name}|{size_bytes}|{strategy}|{whisper_model_name}|{lang_key}|{music_filter_mode}"
    digest = hashlib.sha256(raw_key.encode("utf-8")).hexdigest()[:20]
    safe_stem = re.sub(r"[^A-Za-z0-9._-]+", "_", audio_path.stem)[:60]
    return cache_dir / f"{safe_stem}_{digest}.json"


def load_cached_transcript(
    cache_dir: Optional[Path],
    audio_path: Path,
    size_bytes: int,
    strategy: str,
    whisper_model_name: str,
    language: Optional[str],
    music_filter_mode: str = "yamnet",
) -> Optional[dict[str, Any]]:
    """Load cached transcription dict if metadata matches, else None."""
    if not cache_dir:
        return None
    cpath = _cache_file_path(
        cache_dir, audio_path, size_bytes, strategy, whisper_model_name, language, music_filter_mode
    )
    if not cpath.is_file():
        return None
    try:
        data = json.loads(cpath.read_text(encoding="utf-8"))
        meta = data.get("_cache_meta", {})
        if (
            meta.get("filename") == audio_path.name
            and meta.get("size_bytes") == size_bytes
            and meta.get("strategy") == strategy
            and meta.get("whisper_model") == whisper_model_name
            and meta.get("language") == (language or "auto")
            and meta.get("music_filter", "yamnet") == music_filter_mode
            and "transcript" in data
        ):
            return data["transcript"]
    except Exception:
        return None
    return None


def save_cached_transcript(
    cache_dir: Optional[Path],
    audio_path: Path,
    size_bytes: int,
    strategy: str,
    whisper_model_name: str,
    language: Optional[str],
    transcript: dict[str, Any],
    music_filter_mode: str = "yamnet",
) -> None:
    """Save transcription dict to cache directory."""
    if not cache_dir:
        return
    cache_dir.mkdir(parents=True, exist_ok=True)
    cpath = _cache_file_path(
        cache_dir, audio_path, size_bytes, strategy, whisper_model_name, language, music_filter_mode
    )
    payload = {
        "_cache_meta": {
            "filename": audio_path.name,
            "size_bytes": size_bytes,
            "strategy": strategy,
            "whisper_model": whisper_model_name,
            "language": language or "auto",
            "music_filter": music_filter_mode,
            "cached_at": dt.datetime.now(UTC_TZ).isoformat(),
        },
        "transcript": transcript,
    }
    cpath.write_text(json.dumps(payload, indent=2), encoding="utf-8")


def _overlaps_music_bed(seg_start: float, seg_end: float, bed_ranges: list[tuple[float, float]]) -> bool:
    """Return True if segment overlaps raw YAMNet music-bed frames meaningfully."""
    seg_dur = max(0.1, seg_end - seg_start)
    overlap = 0.0
    for rs, re_ in bed_ranges:
        if re_ <= seg_start:
            continue
        if rs >= seg_end:
            break
        overlap += min(seg_end, re_) - max(seg_start, rs)
    return overlap >= 0.5 and (overlap / seg_dur) >= 0.25


def prepare_full_audio_wav(
    audio_path: Path,
) -> tuple[Path, float, float, float, tempfile.TemporaryDirectory[str]]:
    """Probe duration and extract full-file 16 kHz mono WAV + silencedetect in a temp dir."""
    dur_sec = probe_duration_seconds(audio_path)
    tmp_obj: tempfile.TemporaryDirectory[str] = tempfile.TemporaryDirectory(prefix="wrhu_prefetch_")
    try:
        wav_path = Path(tmp_obj.name) / "full.wav"
        t_ff = time.monotonic()
        sil_sec = extract_wav_and_silence(audio_path, 0.0, dur_sec, wav_path, full_file=True)
        return wav_path, sil_sec, time.monotonic() - t_ff, dur_sec, tmp_obj
    except Exception:
        tmp_obj.cleanup()
        raise


def transcribe_audio_file(
    asr_runner: Any,
    audio_path: Path,
    duration_sec: float,
    strategy: str = "full",
    language: Optional[str] = None,
    batch_size: int = 16,
    music_filter: Optional[YamnetMusicFilter] = None,
    pre_decoded_full: Optional[tuple[Path, float, float]] = None,
) -> tuple[dict[str, Any], dict[str, float]]:
    """
    Run ffmpeg extraction + silencedetect + optional YAMNet music filter + Whisper ASR.

    Returns (transcript_dict, timings_dict).
    """
    primary_windows, fallback_windows = compute_analysis_windows(duration_sec, strategy)
    is_single_full = (
        len(primary_windows) == 1
        and primary_windows[0][0] == 0.0
        and abs(primary_windows[0][1] - duration_sec) < 1.0
    )

    raw_entries: list[dict[str, Any]] = []
    analyzed_seconds = 0.0
    silence_seconds = 0.0
    detected_languages: dict[str, float] = {}
    ffmpeg_total = 0.0
    yamnet_total = 0.0
    asr_total = 0.0
    music_skipped_total = 0.0
    speech_over_music_total = 0.0
    crowd_total = 0.0
    music_only_weighted = 0.0

    with tempfile.TemporaryDirectory(prefix="wrhu_auditor_") as tmp_dir:
        tmp_path = Path(tmp_dir)

        def _run_asr_slice(pcm_slice: Any, offset_sec: float, clip_music_bed: bool, bed_ranges: list[tuple[float, float]]) -> float:
            nonlocal asr_total
            t_asr = time.monotonic()
            transcribe_kwargs: dict[str, Any] = {
                "language": language,
                "vad_filter": True,
                "vad_parameters": {"min_silence_duration_ms": 500},
            }
            if hasattr(asr_runner, "model") and batch_size > 1:
                transcribe_kwargs["batch_size"] = batch_size
            else:
                transcribe_kwargs["beam_size"] = 5

            segments, info = asr_runner.transcribe(pcm_slice, **transcribe_kwargs)
            seg_list = list(segments)
            asr_total += time.monotonic() - t_asr

            if getattr(info, "language", None):
                lang_code = str(info.language)
                prob = float(getattr(info, "language_probability", 0.0) or 0.0)
                detected_languages[lang_code] = max(detected_languages.get(lang_code, 0.0), prob)

            slice_speech = 0.0
            for seg in seg_list:
                text = seg.text.strip()
                if not text or is_whisper_hallucination(text):
                    continue
                rel_start = float(seg.start)
                rel_end = float(seg.end)
                abs_start = offset_sec + rel_start
                abs_end = offset_sec + rel_end
                seg_dur = max(0.0, rel_end - rel_start)
                slice_speech += seg_dur

                has_bed = (
                    _overlaps_music_bed(abs_start, abs_end, bed_ranges)
                    if bed_ranges
                    else clip_music_bed
                )
                raw_entries.append(
                    {
                        "start": round(abs_start, 2),
                        "end": round(abs_end, 2),
                        "timestamp": format_mmss(abs_start),
                        "music_bed": has_bed,
                        "text": text,
                    }
                )
            return slice_speech

        def _process_batch(windows: list[tuple[float, float]], prefix: str) -> float:
            nonlocal analyzed_seconds, silence_seconds, ffmpeg_total, yamnet_total
            nonlocal music_skipped_total, speech_over_music_total, crowd_total, music_only_weighted
            batch_speech = 0.0
            for idx, (w_start, w_end) in enumerate(windows):
                if is_single_full and prefix == "pri" and pre_decoded_full is not None:
                    wav_file, sil_sec, ff_elapsed = pre_decoded_full
                    ffmpeg_total += ff_elapsed
                else:
                    wav_file = tmp_path / f"{prefix}_{idx}.wav"
                    t_ff = time.monotonic()
                    sil_sec = extract_wav_and_silence(
                        audio_path,
                        w_start,
                        w_end,
                        wav_file,
                        full_file=(is_single_full and prefix == "pri"),
                    )
                    ffmpeg_total += time.monotonic() - t_ff

                win_dur = w_end - w_start
                analyzed_seconds += win_dur
                silence_seconds += sil_sec
                audio_pcm = load_wav_float32(wav_file)

                if music_filter is not None:
                    kept_clips, y_sum = music_filter.filter_pcm(audio_pcm, sample_rate=16000)
                    yamnet_total += y_sum["yamnet_seconds"]
                    music_skipped_total += y_sum["music_skipped_seconds"]
                    speech_over_music_total += y_sum["speech_over_music_seconds"]
                    crowd_total += y_sum["crowd_seconds"]
                    music_only_weighted += y_sum["music_ratio"] * win_dur

                    abs_bed_ranges = [(w_start + rs, w_start + re_) for rs, re_ in y_sum["music_bed_ranges"]]
                    for clip in kept_clips:
                        i0 = int(round(clip["start"] * 16000))
                        i1 = int(round(clip["end"] * 16000))
                        if i1 - i0 < 1600:
                            continue
                        batch_speech += _run_asr_slice(
                            audio_pcm[i0:i1],
                            offset_sec=w_start + clip["start"],
                            clip_music_bed=bool(clip.get("music_bed", False)),
                            bed_ranges=abs_bed_ranges,
                        )
                else:
                    batch_speech += _run_asr_slice(
                        audio_pcm,
                        offset_sec=w_start,
                        clip_music_bed=False,
                        bed_ranges=[],
                    )
            return batch_speech

        speech_seconds = _process_batch(primary_windows, "pri")
        if fallback_windows and speech_seconds < 15.0:
            speech_seconds += _process_batch(fallback_windows, "fb")

    raw_entries = filter_whisper_hallucinations(raw_entries)
    raw_entries.sort(key=lambda x: x["start"])
    speech_seconds = sum(max(0.0, e["end"] - e["start"]) for e in raw_entries)
    speech_ratio = round(speech_seconds / analyzed_seconds, 3) if analyzed_seconds > 0 else 0.0
    silence_ratio = round(silence_seconds / analyzed_seconds, 3) if analyzed_seconds > 0 else 0.0
    music_ratio = (
        round(music_only_weighted / analyzed_seconds, 3)
        if (music_filter is not None and analyzed_seconds > 0)
        else 0.0
    )
    primary_lang = (
        max(detected_languages.items(), key=lambda kv: kv[1])[0]
        if detected_languages
        else (language or "unknown")
    )

    transcript = {
        "duration_seconds": round(duration_sec, 1),
        "analyzed_seconds": round(analyzed_seconds, 1),
        "speech_seconds": round(speech_seconds, 1),
        "silence_seconds": round(silence_seconds, 1),
        "speech_ratio": speech_ratio,
        "silence_ratio": silence_ratio,
        "music_filter_used": "yamnet" if music_filter is not None else "off",
        "music_skipped_seconds": round(music_skipped_total, 1),
        "music_ratio": music_ratio,
        "speech_over_music_seconds": round(speech_over_music_total, 1),
        "crowd_seconds": round(crowd_total, 1),
        "detected_language": primary_lang,
        "segments": raw_entries,
    }
    timings = {
        "ffmpeg_seconds": ffmpeg_total,
        "yamnet_seconds": yamnet_total,
        "asr_seconds": asr_total,
    }
    return transcript, timings


def _extract_json_object(raw_content: str) -> dict[str, Any]:
    """Parse JSON object from LLM output, tolerating fenced markdown blocks."""
    text = raw_content.strip()
    if text.startswith("```"):
        lines = text.splitlines()
        if lines and lines[0].startswith("```"):
            lines = lines[1:]
        if lines and lines[-1].strip().startswith("```"):
            lines = lines[:-1]
        text = "\n".join(lines).strip()

    try:
        parsed = json.loads(text)
    except json.JSONDecodeError:
        start = text.find("{")
        end = text.rfind("}")
        if start != -1 and end > start:
            parsed = json.loads(text[start : end + 1])
        else:
            raise

    if not isinstance(parsed, dict):
        raise ValueError("LLM response JSON is not an object")
    return parsed


def sanitize_blind_discovery_json(raw_content: str, duration_sec: float) -> dict[str, Any]:
    """Parse and normalize Pass 1 multi-program blind discovery + promo clues JSON."""
    parsed = _extract_json_object(raw_content)
    max_dur = max(1.0, float(duration_sec))
    raw_programs = parsed.get("programs")
    if not isinstance(raw_programs, list):
        if "show_name" in parsed or "detected_show" in parsed:
            raw_programs = [parsed]
        else:
            raw_programs = []

    programs: list[dict[str, Any]] = []
    for item in raw_programs:
        if not isinstance(item, dict):
            continue
        start_sec = min(max_dur, parse_mmss(item.get("start_mmss"), 0.0))
        end_sec = min(max_dur, parse_mmss(item.get("end_mmss"), max_dur))
        if end_sec <= start_sec:
            end_sec = max_dur if start_sec < max_dur else min(max_dur, start_sec + 1.0)

        ctype = str(item.get("content_type") or "unknown").strip().lower()
        if ctype not in VALID_CONTENT_TYPES:
            ctype = "unknown"

        show_name = str(item.get("show_name") or item.get("detected_show") or "").strip()
        if not show_name:
            show_name = "Unnamed Program"

        try:
            conf = float(item.get("confidence", 0.0))
        except (TypeError, ValueError):
            conf = 0.0
        conf = max(0.0, min(1.0, conf))

        programs.append(
            {
                "start_sec": round(start_sec, 1),
                "end_sec": round(end_sec, 1),
                "start_mmss": format_mmss(start_sec),
                "end_mmss": format_mmss(end_sec),
                "show_name": show_name,
                "name_explicitly_stated": bool(item.get("name_explicitly_stated", False)),
                "host_name": str(item.get("host_name") or item.get("detected_host") or "").strip(),
                "content_type": ctype,
                "language": str(item.get("language") or "").strip(),
                "genre_or_topic": str(item.get("genre_or_topic") or "").strip(),
                "sports_details": str(item.get("sports_details") or "").strip(),
                "confidence": conf,
                "evidence_quotes": [str(q) for q in (item.get("evidence_quotes") or []) if str(q).strip()],
                "reasoning": str(item.get("reasoning") or "").strip(),
            }
        )

    if not programs:
        programs.append(
            {
                "start_sec": 0.0,
                "end_sec": round(max_dur, 1),
                "start_mmss": "00:00",
                "end_mmss": format_mmss(max_dur),
                "show_name": "Unidentified Broadcast",
                "name_explicitly_stated": False,
                "host_name": "",
                "content_type": "unknown",
                "language": "",
                "genre_or_topic": "",
                "sports_details": "",
                "confidence": 0.0,
                "evidence_quotes": [],
                "reasoning": "No structured program segments returned.",
            }
        )

    programs.sort(key=lambda p: (p["start_sec"], p["end_sec"]))

    raw_clues = parsed.get("promo_schedule_clues")
    if raw_clues is None:
        raw_clues = parsed.get("promos_ignored")
    promo_clues: list[dict[str, str]] = []
    if isinstance(raw_clues, list):
        for c in raw_clues:
            if isinstance(c, str) and c.strip():
                promo_clues.append(
                    {
                        "show_name": c.strip(),
                        "mentioned_days": "",
                        "mentioned_time": "",
                        "channel": "unknown",
                        "promo_type": "recurring_show",
                        "timestamp": "",
                        "quote": c.strip(),
                    }
                )
            elif isinstance(c, dict):
                sname = str(c.get("show_name") or "").strip()
                quote = str(c.get("quote") or "").strip()
                if not sname and not quote:
                    continue
                ptype = str(c.get("promo_type") or "recurring_show").strip().lower()
                if ptype not in VALID_PROMO_TYPES:
                    ptype = "recurring_show"
                chan = str(c.get("channel") or "unknown").strip().upper()
                if chan not in ("WRHU", "HAWC", "SPEV"):
                    chan = "unknown"
                promo_clues.append(
                    {
                        "show_name": sname or "Unnamed Promo",
                        "mentioned_days": str(c.get("mentioned_days") or "").strip(),
                        "mentioned_time": str(c.get("mentioned_time") or "").strip(),
                        "channel": chan,
                        "promo_type": ptype,
                        "timestamp": str(c.get("timestamp") or "").strip(),
                        "quote": quote,
                    }
                )

    return {"programs": programs, "promo_schedule_clues": promo_clues}


def sanitize_comparison_json(raw_content: str) -> dict[str, Any]:
    """Parse and normalize Pass 3 schedule comparison JSON."""
    parsed = _extract_json_object(raw_content)
    status = str(parsed.get("status") or "mismatch").strip().lower()
    if status not in VALID_COMPARISON_STATUSES:
        status = "mismatch"
    try:
        conf = float(parsed.get("confidence", 0.5))
    except (TypeError, ValueError):
        conf = 0.5
    return {
        "status": status,
        "confidence": max(0.0, min(1.0, conf)),
        "explanation": str(parsed.get("explanation") or "").strip(),
    }


def _format_transcript_for_llm(segments: list[dict[str, Any]], max_chars: int = 24000) -> str:
    """Format timestamped transcript lines, marking speech over background music beds."""
    if not segments:
        return "(No speech detected)"
    lines = []
    for s in segments:
        bed_tag = " (music bed)" if s.get("music_bed") else ""
        lines.append(f"[{s['timestamp']}]{bed_tag} {s['text']}")
    joined = "\n".join(lines)
    if len(joined) <= max_chars:
        return joined

    n = len(lines)
    head = lines[: max(1, n // 3)]
    mid_start = max(len(head), (n // 2) - (n // 10))
    mid_end = min(n, mid_start + max(1, n // 5))
    mid = lines[mid_start:mid_end]
    tail = lines[max(mid_end, n - max(1, n // 3)) :]
    combined = (
        head
        + ["... [transcript condensed to fit context] ..."]
        + mid
        + ["... [transcript condensed to fit context] ..."]
        + tail
    )
    out = "\n".join(combined)
    return out[:max_chars]


def _ollama_chat_json(
    ollama_url: str,
    model: str,
    system_prompt: str,
    user_prompt: str,
    keep_alive: str = "10m",
    timeout: int = 180,
) -> str:
    """Send a JSON-formatted chat request to local Ollama."""
    import requests

    resp = requests.post(
        f"{ollama_url.rstrip('/')}/api/chat",
        json={
            "model": model,
            "think": False,
            "format": "json",
            "stream": False,
            "keep_alive": keep_alive,
            "options": {"temperature": 0.1},
            "messages": [
                {"role": "system", "content": system_prompt},
                {"role": "user", "content": user_prompt},
            ],
        },
        timeout=timeout,
    )
    resp.raise_for_status()
    data = resp.json()
    return str(data.get("message", {}).get("content", ""))


def discover_programs_blind(
    ollama_url: str,
    model: str,
    tag: str,
    slot_start_local: dt.datetime,
    slot_end_local: dt.datetime,
    transcript_data: dict[str, Any],
    hint_roster: Optional[list[dict[str, Any]]] = None,
    keep_alive: str = "10m",
    timeout: int = 180,
) -> tuple[dict[str, Any], float]:
    """
    Pass 1 (100% blind by default): identify airing programs + promo schedule clues.

    Returns (discovery_dict, llm_elapsed_seconds).
    """
    t0 = time.monotonic()
    dur_sec = float(transcript_data["duration_seconds"])
    segments = transcript_data["segments"]

    if not segments:
        if transcript_data["silence_ratio"] >= 0.85:
            result = {
                "programs": [
                    {
                        "start_sec": 0.0,
                        "end_sec": round(dur_sec, 1),
                        "start_mmss": "00:00",
                        "end_mmss": format_mmss(dur_sec),
                        "show_name": "Dead Air / Silence",
                        "name_explicitly_stated": False,
                        "host_name": "",
                        "content_type": "dead_air",
                        "language": "",
                        "genre_or_topic": "Silence",
                        "sports_details": "",
                        "confidence": 0.95,
                        "evidence_quotes": [],
                        "reasoning": (
                            f"Detected {transcript_data['silence_ratio'] * 100:.0f}% silence "
                            f"with 0 speech segments."
                        ),
                    }
                ],
                "promo_schedule_clues": [],
            }
        else:
            result = {
                "programs": [
                    {
                        "start_sec": 0.0,
                        "end_sec": round(dur_sec, 1),
                        "start_mmss": "00:00",
                        "end_mmss": format_mmss(dur_sec),
                        "show_name": "Automated / Unhosted Music Block",
                        "name_explicitly_stated": False,
                        "host_name": "",
                        "content_type": "automated_music",
                        "language": "",
                        "genre_or_topic": "Continuous music without DJ speech or promos",
                        "sports_details": "",
                        "confidence": 0.90,
                        "evidence_quotes": [],
                        "reasoning": (
                            f"0 speech segments after music filter (music_ratio={transcript_data.get('music_ratio', 0.0)}, "
                            f"silence_ratio={transcript_data['silence_ratio']})."
                        ),
                    }
                ],
                "promo_schedule_clues": [],
            }
        return result, time.monotonic() - t0

    transcript_text = _format_transcript_for_llm(segments)
    context_payload: dict[str, Any] = {
        "channel_tag": tag,
        "window_local": (
            f"{slot_start_local.strftime('%Y-%m-%d (%a) %H:%M %Z')} to "
            f"{slot_end_local.strftime('%H:%M %Z')}"
        ),
        "audio_duration_mmss": format_mmss(dur_sec),
        "acoustic_metrics": {
            "duration_seconds": transcript_data["duration_seconds"],
            "speech_seconds": transcript_data["speech_seconds"],
            "speech_ratio": transcript_data["speech_ratio"],
            "silence_ratio": transcript_data["silence_ratio"],
            "music_filter_used": transcript_data.get("music_filter_used", "off"),
            "music_skipped_seconds": transcript_data.get("music_skipped_seconds", 0.0),
            "music_ratio": transcript_data.get("music_ratio", 0.0),
            "speech_over_music_seconds": transcript_data.get("speech_over_music_seconds", 0.0),
            "crowd_seconds": transcript_data.get("crowd_seconds", 0.0),
            "detected_language": transcript_data.get("detected_language", "unknown"),
        },
    }
    if hint_roster:
        context_payload["optional_hint_roster"] = hint_roster[:80]

    system_prompt = (
        "You are an independent broadcast compliance logger auditing WRHU 88.7 FM "
        "(Hofstra University) and its sister streams (HAWC, SPEV).\n"
        "You are given ONLY the filtered speech transcript (regular music songs have already been "
        "skipped, while speech over background music beds is marked '(music bed)') and acoustic "
        "metrics for one recording slot — do NOT assume any preset schedule.\n\n"
        "CRITICAL RULES:\n"
        "1. WHAT IS CURRENTLY ON AIR ('programs'):\n"
        "   - Identify 1 or more distinct programs ONLY when the actual program changes (e.g. "
        "previous show wrapping up 00:00-02:00, or a 30-minute show switch at ~30:00).\n"
        "   - Do NOT split one continuous show into an 'Unnamed Music Block' just because there is "
        "a timestamp gap between DJ breaks — regular songs were intentionally skipped!\n"
        "   - Do NOT create a separate 'programs' entry for an upcoming-show promo (e.g. a 30s promo "
        "for 'Morning Wake Up Call' airing at 2:57 PM Saturday belongs in 'promo_schedule_clues', "
        "NOT in 'programs'). Only use 'psa_underwriting' in 'programs' if an extended standalone "
        "station ID/underwriting block (>=2 min) spans a show boundary.\n"
        "2. EXACT SHOW TITLES:\n"
        "   - Extract the exact spoken show title whenever stated (e.g. 'Sabato Italiano', "
        "'A Taste of Ireland', \"Michael Clark's Irish Museum Radio Hour\"), setting "
        "name_explicitly_stated=true. Correct obvious Whisper phonetic quirks when confirmed by "
        "context (e.g. 'In a kiakarata' -> 'Una Chiacchierata').\n"
        "   - If the show title is never stated, set name_explicitly_stated=false and give a clear "
        "descriptive label instead of 'unknown'.\n"
        "3. PROMO SCHEDULE MINING ('promo_schedule_clues'):\n"
        "   - Segments marked '(music bed)' are very often station promos, show sweepers, or DJ "
        "talk-ups! Whenever a promo or liner mentions ANY show name (including upcoming shows, "
        "sports broadcasts, or current-show schedule reminders) with or without days/times, "
        "extract it into 'promo_schedule_clues'.\n"
        "   - Use promo_type='current_show_liner' if it promotes the show currently on air, "
        "'recurring_show' for other scheduled shows (e.g. 'Morning Wake Up Call Mon-Thu 8-9 AM', "
        "'Souvenir d'Italia 9 to 12'), 'sports_game' for upcoming games, or 'one_off_event'.\n"
        "4. LIVE SPORTS & WHISPER QUIRKS:\n"
        "   - Live play-by-play, score/clock calls, or high crowd_seconds indicate 'sports_live'.\n"
        "   - Expect ASR phonetic quirks on 'WRHU' ('W-R-H-U', 'WRHO') and 'Hofstra'.\n\n"
        "Return ONLY valid JSON matching this schema:\n"
        "{\n"
        '  "programs": [\n'
        "    {\n"
        '      "start_mmss": "00:00",\n'
        f'      "end_mmss": "{format_mmss(dur_sec)}",\n'
        '      "show_name": "string",\n'
        '      "name_explicitly_stated": true,\n'
        '      "host_name": "string",\n'
        '      "content_type": "live_dj_music" | "talk_news" | "sports_live" | "cultural_ethnic" | "syndicated_recorded" | "automated_music" | "psa_underwriting" | "dead_air" | "unknown",\n'
        '      "language": "string",\n'
        '      "genre_or_topic": "string",\n'
        '      "sports_details": "string",\n'
        '      "confidence": 0.9,\n'
        '      "evidence_quotes": ["exact short quote from transcript"],\n'
        '      "reasoning": "concise explanation grounded in timestamps and quotes"\n'
        "    }\n"
        "  ],\n"
        '  "promo_schedule_clues": [\n'
        "    {\n"
        '      "show_name": "string",\n'
        '      "mentioned_days": "string",\n'
        '      "mentioned_time": "string",\n'
        '      "channel": "WRHU" | "HAWC" | "SPEV" | "unknown",\n'
        '      "promo_type": "recurring_show" | "sports_game" | "one_off_event" | "current_show_liner",\n'
        '      "timestamp": "MM:SS",\n'
        '      "quote": "exact short quote"\n'
        "    }\n"
        "  ]\n"
        "}"
    )

    user_prompt = (
        f"AUDIO METADATA:\n{json.dumps(context_payload, indent=2)}\n\n"
        f"TIMESTAMPED TRANSCRIPT:\n{transcript_text}"
    )

    raw_reply = _ollama_chat_json(
        ollama_url, model, system_prompt, user_prompt, keep_alive=keep_alive, timeout=timeout
    )
    return sanitize_blind_discovery_json(raw_reply, dur_sec), time.monotonic() - t0


def _norm_label(text: str) -> str:
    """Normalize show/host names for cross-hour continuity matching."""
    return re.sub(r"[^a-z0-9]+", " ", text.lower()).strip()


def reconstruct_schedule_blind(
    hourly_analyses: list[dict[str, Any]],
    gap_tolerance_sec: float = 180.0,
) -> list[dict[str, Any]]:
    """
    Pass 2: Stitch discovered segments across adjacent hours into a clean schedule.
    """
    raw_blocks: list[dict[str, Any]] = []

    for slot in hourly_analyses:
        slot_start_utc = dt.datetime.fromisoformat(slot["start_utc"])
        slot_dur = float(slot["transcript"]["duration_seconds"])
        programs = slot["discovery"]["programs"]
        keep_all_short = slot_dur < 180.0

        for prog in programs:
            seg_dur = float(prog["end_sec"]) - float(prog["start_sec"])
            if not keep_all_short and seg_dur < 120.0 and prog["content_type"] == "psa_underwriting":
                continue

            abs_start_utc = slot_start_utc + dt.timedelta(seconds=float(prog["start_sec"]))
            abs_end_utc = slot_start_utc + dt.timedelta(seconds=float(prog["end_sec"]))
            raw_blocks.append(
                {
                    "tag": slot["tag"],
                    "start_utc": abs_start_utc,
                    "end_utc": abs_end_utc,
                    "show_name": prog["show_name"],
                    "name_explicitly_stated": bool(prog["name_explicitly_stated"]),
                    "host_name": prog["host_name"],
                    "content_type": prog["content_type"],
                    "language": prog["language"],
                    "genre_or_topic": prog["genre_or_topic"],
                    "sports_details": prog["sports_details"],
                    "confidence": float(prog["confidence"]),
                    "evidence_quotes": list(prog["evidence_quotes"]),
                    "source_files": [slot["source"]],
                }
            )

    raw_blocks.sort(key=lambda b: (b["tag"], b["start_utc"], b["end_utc"]))

    merged: list[dict[str, Any]] = []
    for blk in raw_blocks:
        if not merged:
            merged.append(blk)
            continue

        prev = merged[-1]
        gap_sec = (blk["start_utc"] - prev["end_utc"]).total_seconds()
        same_tag = blk["tag"] == prev["tag"]
        contiguous = -gap_tolerance_sec <= gap_sec <= gap_tolerance_sec

        same_show = False
        if same_tag and contiguous:
            prev_name = _norm_label(prev["show_name"])
            cur_name = _norm_label(blk["show_name"])
            prev_host = _norm_label(prev["host_name"])
            cur_host = _norm_label(blk["host_name"])

            if prev_name and cur_name and prev_name == cur_name:
                same_show = True
            elif (
                prev_host
                and cur_host
                and prev_host == cur_host
                and prev_host != "unknown"
                and (not prev["name_explicitly_stated"] or not blk["name_explicitly_stated"])
            ):
                same_show = True

        if same_show:
            prev["end_utc"] = max(prev["end_utc"], blk["end_utc"])
            if blk["name_explicitly_stated"] and not prev["name_explicitly_stated"]:
                prev["show_name"] = blk["show_name"]
                prev["name_explicitly_stated"] = True
                prev["content_type"] = blk["content_type"]
            if blk["host_name"] and not prev["host_name"]:
                prev["host_name"] = blk["host_name"]
            if blk["sports_details"] and not prev["sports_details"]:
                prev["sports_details"] = blk["sports_details"]
            if blk["genre_or_topic"] and not prev["genre_or_topic"]:
                prev["genre_or_topic"] = blk["genre_or_topic"]
            prev["confidence"] = round(max(prev["confidence"], blk["confidence"]), 2)
            for q in blk["evidence_quotes"]:
                if q not in prev["evidence_quotes"] and len(prev["evidence_quotes"]) < 6:
                    prev["evidence_quotes"].append(q)
            for sf in blk["source_files"]:
                if sf not in prev["source_files"]:
                    prev["source_files"].append(sf)
        else:
            merged.append(blk)

    formatted: list[dict[str, Any]] = []
    for blk in merged:
        st_local = blk["start_utc"].astimezone(STATION_TZ)
        en_local = blk["end_utc"].astimezone(STATION_TZ)
        formatted.append(
            {
                "tag": blk["tag"],
                "start_local": st_local.strftime("%Y-%m-%d %H:%M %Z"),
                "end_local": en_local.strftime("%Y-%m-%d %H:%M %Z"),
                "window_local": f"{st_local.strftime('%Y-%m-%d %H:%M')}-{en_local.strftime('%H:%M %Z')}",
                "start_utc": blk["start_utc"].isoformat(),
                "end_utc": blk["end_utc"].isoformat(),
                "duration_minutes": round((blk["end_utc"] - blk["start_utc"]).total_seconds() / 60.0, 1),
                "show_name": blk["show_name"],
                "name_explicitly_stated": blk["name_explicitly_stated"],
                "host_name": blk["host_name"],
                "content_type": blk["content_type"],
                "language": blk["language"],
                "genre_or_topic": blk["genre_or_topic"],
                "sports_details": blk["sports_details"],
                "confidence": round(blk["confidence"], 2),
                "evidence_quotes": blk["evidence_quotes"],
                "source_files": blk["source_files"],
            }
        )
    return formatted


def aggregate_promo_clues(hourly_analyses: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """Deduplicate promo schedule clues across all analyzed hours/clips."""
    grouped: dict[tuple[str, str, str, str], dict[str, Any]] = {}

    for slot in hourly_analyses:
        clues = slot["discovery"].get("promo_schedule_clues") or []
        for clue in clues:
            key = (
                _norm_label(clue.get("show_name", "")),
                _norm_label(clue.get("mentioned_days", "")),
                _norm_label(clue.get("mentioned_time", "")),
                str(clue.get("promo_type", "recurring_show")),
            )
            heard_ref = {
                "tag": slot["tag"],
                "window_local": slot["window_local"],
                "timestamp": clue.get("timestamp", ""),
            }
            if key not in grouped:
                grouped[key] = {
                    "show_name": clue.get("show_name", ""),
                    "mentioned_days": clue.get("mentioned_days", ""),
                    "mentioned_time": clue.get("mentioned_time", ""),
                    "channel": clue.get("channel", "unknown"),
                    "promo_type": clue.get("promo_type", "recurring_show"),
                    "seen_count": 1,
                    "quotes": [clue["quote"]] if clue.get("quote") else [],
                    "heard_at": [heard_ref],
                }
            else:
                item = grouped[key]
                item["seen_count"] += 1
                if item["channel"] == "unknown" and clue.get("channel", "unknown") != "unknown":
                    item["channel"] = clue["channel"]
                q = clue.get("quote", "")
                if q and q not in item["quotes"] and len(item["quotes"]) < 4:
                    item["quotes"].append(q)
                if len(item["heard_at"]) < 8:
                    item["heard_at"].append(heard_ref)

    out = list(grouped.values())
    out.sort(key=lambda c: (-c["seen_count"], c["show_name"].lower()))
    return out


def compare_with_reference_schedule(
    reconstructed: list[dict[str, Any]],
    schedule_events: list[ScheduleEvent],
    ollama_url: str,
    model: str,
    use_llm: bool = True,
    keep_alive: str = "10m",
) -> list[dict[str, Any]]:
    """
    Pass 3 (Post-hoc only): compare blindly discovered blocks against reference schedule.
    """
    comparisons: list[dict[str, Any]] = []

    for blk in reconstructed:
        st_utc = dt.datetime.fromisoformat(blk["start_utc"])
        en_utc = dt.datetime.fromisoformat(blk["end_utc"])
        ctx = find_schedule_context(st_utc, en_utc, blk["tag"], schedule_events)
        scheduled_list = ctx["scheduled"]

        if not scheduled_list:
            comparisons.append(
                {
                    "tag": blk["tag"],
                    "window_local": blk["window_local"],
                    "on_air_show": blk["show_name"],
                    "scheduled_events": [],
                    "status": "unscheduled_on_air",
                    "confidence": blk["confidence"],
                    "explanation": "Audio aired a program during a time with no scheduled event in reference.",
                }
            )
            continue

        sched_names = [s["event_name"] for s in scheduled_list if s]
        if not use_llm:
            on_norm = _norm_label(blk["show_name"])
            matched = any(
                on_norm and (_norm_label(n) in on_norm or on_norm in _norm_label(n))
                for n in sched_names
            )
            status = "match" if matched else ("unnamed_on_air" if not blk["name_explicitly_stated"] else "mismatch")
            comparisons.append(
                {
                    "tag": blk["tag"],
                    "window_local": blk["window_local"],
                    "on_air_show": blk["show_name"],
                    "scheduled_events": scheduled_list,
                    "status": status,
                    "confidence": blk["confidence"],
                    "explanation": "String-matched post-hoc (--no-llm).",
                }
            )
            continue

        prompt_ctx = {
            "discovered_on_air": {
                "tag": blk["tag"],
                "window_local": blk["window_local"],
                "show_name": blk["show_name"],
                "name_explicitly_stated": blk["name_explicitly_stated"],
                "host_name": blk["host_name"],
                "content_type": blk["content_type"],
                "genre_or_topic": blk["genre_or_topic"],
                "sports_details": blk["sports_details"],
                "evidence_quotes": blk["evidence_quotes"],
            },
            "reference_schedule": ctx,
        }

        sys_prompt = (
            "You are auditing a radio station's graphic scheduler AFTER an independent audio "
            "discovery pass already determined what actually aired.\n"
            "Compare 'discovered_on_air' against 'reference_schedule.scheduled' (and check "
            "'previous'/'next' for overruns or early starts).\n"
            "Pick ONE status:\n"
            "- 'match': discovered audio matches the scheduled event\n"
            "- 'mismatch': discovered audio is clearly a different show/sport/automation\n"
            "- 'boundary_drift': matches adjacent event or partial overlap / overrun\n"
            "- 'unscheduled_on_air': no matching scheduled event\n"
            "- 'unnamed_on_air': audio had no explicit title and cannot confirm or deny\n\n"
            'Return ONLY valid JSON: {"status": "...", "confidence": 0.9, "explanation": "..."}'
        )

        raw = _ollama_chat_json(
            ollama_url,
            model,
            sys_prompt,
            json.dumps(prompt_ctx, indent=2),
            keep_alive=keep_alive,
        )
        verdict = sanitize_comparison_json(raw)
        comparisons.append(
            {
                "tag": blk["tag"],
                "window_local": blk["window_local"],
                "on_air_show": blk["show_name"],
                "scheduled_events": scheduled_list,
                "status": verdict["status"],
                "confidence": verdict["confidence"],
                "explanation": verdict["explanation"],
            }
        )

    return comparisons


def build_whisper_runner(
    model_name: str,
    device: str,
    compute_type: str,
    batch_size: int = 16,
) -> Any:
    """Initialize faster-whisper WhisperModel (and BatchedInferencePipeline if batch_size > 1)."""
    preload_cuda_libs()
    from faster_whisper import BatchedInferencePipeline, WhisperModel

    resolved_device = device
    if resolved_device == "auto":
        try:
            import ctranslate2
            resolved_device = "cuda" if ctranslate2.get_cuda_device_count() > 0 else "cpu"
        except Exception:
            resolved_device = "cpu"

    resolved_compute = compute_type
    if resolved_compute == "auto":
        resolved_compute = "float16" if resolved_device == "cuda" else "int8"

    model = WhisperModel(model_name, device=resolved_device, compute_type=resolved_compute)
    if batch_size > 1:
        return BatchedInferencePipeline(model=model)
    return model


def capture_live_stream(stream_url: str, duration: int, out_path: Path) -> None:
    """Record a fixed-duration clip from a live Icecast/HLS stream via ffmpeg."""
    cmd = [
        "ffmpeg",
        "-y",
        "-nostdin",
        "-hide_banner",
        "-loglevel", "error",
        "-t", str(duration),
        "-i", stream_url,
        "-ac", "1",
        "-ar", "16000",
        str(out_path),
    ]
    subprocess.run(cmd, check=True)


def render_markdown_report(report: dict[str, Any], title: str) -> str:
    """Format blind reconstructed schedule, promo clues, optional comparison, and evidence."""
    reconstructed = report["reconstructed_schedule"]
    promo_clues = report.get("promo_schedule_clues") or []
    hourly = report["hourly_analyses"]
    comparisons = report.get("schedule_comparison") or []

    lines = [
        f"# {title}",
        "",
        f"Generated: {dt.datetime.now(STATION_TZ).strftime('%Y-%m-%d %H:%M:%S %Z')}",
        "",
    ]

    by_day: dict[dt.date, list[dict[str, Any]]] = {}
    for blk in reconstructed:
        st_local = dt.datetime.fromisoformat(blk["start_utc"]).astimezone(STATION_TZ)
        by_day.setdefault(st_local.date(), []).append(blk)

    if len(by_day) >= 2:
        lines.extend([
            "## Independently Reconstructed Weekly Program Schedule",
            "",
        ])
        for day_date in sorted(by_day.keys()):
            lines.extend([
                f"### {day_date.strftime('%A, %Y-%m-%d')}",
                "",
                "| Local Time | Tag | Duration | Detected Show | Explicit? | Host | Type | Lang | Conf |",
                "|---|---|---|---|---|---|---|---|---|",
            ])
            for blk in by_day[day_date]:
                st_l = dt.datetime.fromisoformat(blk["start_utc"]).astimezone(STATION_TZ)
                en_l = dt.datetime.fromisoformat(blk["end_utc"]).astimezone(STATION_TZ)
                time_col = (
                    f"{st_l.strftime('%H:%M')}-{en_l.strftime('%H:%M %Z')}"
                    if st_l.date() == en_l.date()
                    else f"{st_l.strftime('%H:%M')}-{en_l.strftime('%Y-%m-%d %H:%M %Z')}"
                )
                explicit = "Yes" if blk["name_explicitly_stated"] else "No (inferred)"
                host = blk["host_name"] or "-"
                lang = blk["language"] or "-"
                lines.append(
                    f"| {time_col} | {blk['tag']} | {blk['duration_minutes']}m | "
                    f"{blk['show_name']} | {explicit} | {host} | {blk['content_type']} | "
                    f"{lang} | {blk['confidence']:.2f} |"
                )
            lines.append("")
    else:
        lines.extend([
            "## Independently Reconstructed Program Schedule (Blind Audio Analysis)",
            "",
            "| Local Window | Tag | Duration | Detected Show | Explicit? | Host | Type | Lang | Conf |",
            "|---|---|---|---|---|---|---|---|---|",
        ])
        for blk in reconstructed:
            explicit = "Yes" if blk["name_explicitly_stated"] else "No (inferred)"
            host = blk["host_name"] or "-"
            lang = blk["language"] or "-"
            lines.append(
                f"| {blk['window_local']} | {blk['tag']} | {blk['duration_minutes']}m | "
                f"{blk['show_name']} | {explicit} | {host} | {blk['content_type']} | "
                f"{lang} | {blk['confidence']:.2f} |"
            )

    if promo_clues:
        lines.extend([
            "",
            "## Schedule Clues Extracted From On-Air Promos",
            "",
            "| Show Name | Mentioned Days | Mentioned Time | Channel | Type | Seen | Sample Quote |",
            "|---|---|---|---|---|---|---|",
        ])
        for clue in promo_clues:
            days = clue.get("mentioned_days") or "-"
            tstr = clue.get("mentioned_time") or "-"
            quote = (clue.get("quotes") or [""])[0].replace("|", "/")
            lines.append(
                f"| {clue['show_name']} | {days} | {tstr} | {clue['channel']} | "
                f"`{clue['promo_type']}` | {clue['seen_count']}x | {quote} |"
            )

    if comparisons:
        lines.extend([
            "",
            "## Post-Hoc Comparison vs. Reference Schedule",
            "",
            "| Local Window | Tag | On-Air (Audio) | Reference Scheduled | Status | Explanation |",
            "|---|---|---|---|---|---|",
        ])
        for cmp_item in comparisons:
            sched_str = ", ".join(s["event_name"] for s in cmp_item["scheduled_events"]) or "(none)"
            lines.append(
                f"| {cmp_item['window_local']} | {cmp_item['tag']} | {cmp_item['on_air_show']} | "
                f"{sched_str} | `{cmp_item['status']}` | {cmp_item['explanation']} |"
            )

    lines.extend(["", "## Per-Slot Evidence & Transcript Excerpts", ""])
    for slot in hourly:
        disc = slot["discovery"]
        tr = slot["transcript"]
        lines.append(f"### {slot['window_local']} ({slot['tag']})")
        lines.append(f"- **Source:** `{slot['source']}`")
        lines.append(
            f"- **Acoustic Metrics:** Speech `{tr['speech_seconds']}s` / `{tr['analyzed_seconds']}s` "
            f"(`{tr['speech_ratio'] * 100:.1f}%`) | Music Skipped `{tr.get('music_skipped_seconds', 0.0)}s` "
            f"| Speech Over Music `{tr.get('speech_over_music_seconds', 0.0)}s` "
            f"| Silence `{tr['silence_seconds']}s` | Whisper Lang `{tr.get('detected_language', 'unknown')}`"
        )
        lines.append("- **Discovered Programs:**")
        for prog in disc["programs"]:
            stated = "explicitly stated" if prog["name_explicitly_stated"] else "inferred"
            host_bit = f", Host: {prog['host_name']}" if prog["host_name"] else ""
            lines.append(
                f"  - `[{prog['start_mmss']}-{prog['end_mmss']}]` **{prog['show_name']}** "
                f"({stated}, `{prog['content_type']}`{host_bit}, conf `{prog['confidence']:.2f}`)"
            )
            if prog.get("genre_or_topic"):
                lines.append(f"    - Topic/Genre: {prog['genre_or_topic']}")
            if prog.get("sports_details"):
                lines.append(f"    - Sports Details: {prog['sports_details']}")
            if prog.get("reasoning"):
                lines.append(f"    - Reasoning: {prog['reasoning']}")
            for q in prog.get("evidence_quotes") or []:
                lines.append(f"    - Quote: \"{q}\"")

        slot_clues = disc.get("promo_schedule_clues") or []
        if slot_clues:
            lines.append("- **Promo Schedule Clues:**")
            for c in slot_clues:
                when = " ".join(x for x in [c.get("mentioned_days"), c.get("mentioned_time")] if x) or "time not stated"
                lines.append(
                    f"  - `[{c.get('timestamp') or '--:--'}]` **{c['show_name']}** ({when}, `{c['promo_type']}`): "
                    f"\"{c.get('quote', '')}\""
                )

        excerpt_limit = 4 if len(hourly) > 24 else 12
        if tr["segments"]:
            lines.append("- **Transcript Excerpts:**")
            for seg in tr["segments"][:excerpt_limit]:
                bed = " *(music bed)*" if seg.get("music_bed") else ""
                lines.append(f"  - `[{seg['timestamp']}]`{bed} {seg['text']}")
            if len(tr["segments"]) > excerpt_limit:
                lines.append(f"  - *(... {len(tr['segments']) - excerpt_limit} more segments)*")
        lines.append("")

    return "\n".join(lines)


def print_console_summary(report: dict[str, Any]) -> None:
    """Print reconstructed blind schedule, promo clues, and optional comparison to stdout."""
    print("=== Independently Reconstructed Program Schedule (Blind) ===")
    for blk in report["reconstructed_schedule"]:
        tag_type = "explicit" if blk["name_explicitly_stated"] else "inferred"
        host = f" | host={blk['host_name']}" if blk["host_name"] else ""
        print(
            f"[{blk['window_local']}] {blk['tag']} | {blk['show_name']} "
            f"({tag_type}, {blk['content_type']}, conf={blk['confidence']:.2f}{host})"
        )
        if blk.get("genre_or_topic"):
            print(f"    topic: {blk['genre_or_topic']}")
        for q in blk.get("evidence_quotes", [])[:2]:
            print(f"    quote: \"{q}\"")

    promo_clues = report.get("promo_schedule_clues") or []
    if promo_clues:
        print("\n=== Schedule Clues Extracted From On-Air Promos ===")
        for clue in promo_clues:
            when = " ".join(x for x in [clue.get("mentioned_days"), clue.get("mentioned_time")] if x) or "time unspecified"
            print(
                f"  - {clue['show_name']} ({when}) [{clue['promo_type']}, {clue['channel']}, "
                f"seen {clue['seen_count']}x]"
            )

    comparisons = report.get("schedule_comparison") or []
    if comparisons:
        print("\n=== Post-Hoc Comparison vs. Reference Schedule ===")
        for cmp_item in comparisons:
            sched = ", ".join(s["event_name"] for s in cmp_item["scheduled_events"]) or "(none)"
            print(
                f"[{cmp_item['window_local']}] {cmp_item['tag']} | status={cmp_item['status']} | "
                f"audio='{cmp_item['on_air_show']}' vs sched='{sched}'"
            )
            if cmp_item.get("explanation"):
                print(f"    -> {cmp_item['explanation']}")


def _atomic_write_text(path: Path, text: str) -> None:
    """Atomically write UTF-8 text via a temporary sibling file."""
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp_path = path.with_name(f".{path.name}.tmp")
    tmp_path.write_text(text, encoding="utf-8")
    os.replace(tmp_path, path)


def write_outputs(
    report: dict[str, Any],
    output_json: Optional[Path],
    output_md: Optional[Path],
    title: str,
) -> None:
    """Persist JSON and Markdown reports atomically if requested."""
    if output_json:
        _atomic_write_text(output_json, json.dumps(report, indent=2))
    if output_md:
        _atomic_write_text(output_md, render_markdown_report(report, title))


def add_common_args(parser: argparse.ArgumentParser) -> None:
    """Attach shared ASR, YAMNet, Ollama, cache, and post-hoc schedule flags."""
    parser.add_argument(
        "--compare-schedule", "--schedule", dest="compare_schedule", type=Path,
        help="Optional reference schedule JSON for POST-HOC comparison only (never shown to Pass 1)",
    )
    parser.add_argument(
        "--hint-roster", type=Path,
        help="Optional opt-in JSON show roster to hint Pass 1 (disabled by default for blind discovery)",
    )
    parser.add_argument("--tag-map", default="1:WRHU,2:HAWC,3:SPEV", help="Scheduler tag_id:TAG mapping")
    parser.add_argument("--whisper-model", default="large-v3-turbo", help="faster-whisper model name")
    parser.add_argument("--device", default="auto", choices=["auto", "cuda", "cpu"])
    parser.add_argument("--compute-type", default="auto", choices=["auto", "float16", "int8", "float32"])
    parser.add_argument("--language", default="auto", help="Whisper language code (default: auto)")
    parser.add_argument("--batch-size", type=int, default=16, help="BatchedInferencePipeline batch size (1=sequential)")
    parser.add_argument(
        "--music-filter", default="auto", choices=["auto", "yamnet", "off"],
        help="Skip regular music while preserving speech/promos over music beds (default: auto)",
    )
    parser.add_argument(
        "--yamnet-repo", default="mydubber-org/yamnet-onnx",
        help="Hugging Face repo ID containing yamnet.onnx and yamnet_class_map.csv",
    )
    parser.add_argument("--cache-dir", type=Path, help="Optional directory to cache raw per-file transcripts")
    parser.add_argument("--ollama-url", default="http://127.0.0.1:11434")
    parser.add_argument("--ollama-model", default="gemma4:26b")
    parser.add_argument("--no-llm", action="store_true", help="Transcribe only, skip Ollama classification")
    parser.add_argument("--output-json", type=Path, help="Write full JSON report to path")
    parser.add_argument("--output-md", type=Path, help="Write Markdown report to path")


def build_parser() -> argparse.ArgumentParser:
    """Build CLI argument parser."""
    parser = argparse.ArgumentParser(
        description="WRHU Independent Audio Schedule Auditor (blind discovery + optional post-hoc comparison)"
    )
    sub = parser.add_subparsers(dest="command", required=True)

    p_air = sub.add_parser("audit-aircheck", help="Audit recorded MP3 airchecks from NAS archive")
    p_air.add_argument("--archive-dir", type=Path, default=Path("/mnt/wrhu-logger"))
    p_air.add_argument("--tag", default="WRHU", help="Comma-separated tags (WRHU,HAWC,SPEV) or 'all'")
    p_air.add_argument("--stream", help="Optional stream folder override (e.g. stream1)")
    p_air.add_argument("--date", help="Local date YYYY-MM-DD (America/New_York)")
    p_air.add_argument("--start", help="Local start datetime YYYY-MM-DD or YYYY-MM-DD HH:MM")
    p_air.add_argument("--end", help="Local end datetime YYYY-MM-DD or YYYY-MM-DD HH:MM")
    p_air.add_argument("--hours", help="Local hour filter, e.g. '14' or '13-15' or '9,14'")
    p_air.add_argument("--file", type=Path, help="Audit a single audio file directly")
    p_air.add_argument("--strategy", default="full", choices=["full", "smart"])
    p_air.add_argument(
        "--no-prefetch", action="store_true",
        help="Disable background SMB/ffmpeg prefetch during multi-file audits",
    )
    p_air.add_argument(
        "--prefetch-workers", type=int, default=2,
        help="Number of background SMB/ffmpeg prefetch workers (default: 2)",
    )
    p_air.add_argument(
        "--checkpoint-every", type=int, default=6,
        help="Save partial JSON/Markdown outputs every N hours during multi-hour audits (0=only at end)",
    )
    add_common_args(p_air)

    p_live = sub.add_parser("check-live", help="Capture and analyze live Icecast/HLS stream")
    p_live.add_argument("--tag", default="WRHU", choices=["WRHU", "HAWC", "SPEV"])
    p_live.add_argument("--stream-url", help="Override live stream URL")
    p_live.add_argument("--duration", type=int, default=120, help="Capture duration in seconds")
    p_live.add_argument("--interval", type=int, default=0, help="Loop every N seconds (0 = run once)")
    add_common_args(p_live)

    return parser


def parse_local_dt(spec: str, is_end: bool = False) -> dt.datetime:
    """Parse date or datetime string in America/New_York."""
    spec = spec.strip()
    if len(spec) == 10:
        d = dt.date.fromisoformat(spec)
        if is_end:
            d += dt.timedelta(days=1)
        return dt.datetime(d.year, d.month, d.day, 0, 0, tzinfo=STATION_TZ)
    parsed = dt.datetime.fromisoformat(spec)
    if parsed.tzinfo is None:
        return parsed.replace(tzinfo=STATION_TZ)
    return parsed.astimezone(STATION_TZ)


def resolve_tags_arg(tag_arg: str, stream_arg: Optional[str]) -> list[str]:
    """Resolve --tag / --stream CLI arguments into uppercase tag list."""
    if stream_arg:
        out = []
        for s in stream_arg.split(","):
            sk = normalize_stream_key(s.strip())
            out.append(STREAM_TO_TAG.get(sk, sk.upper()))
        return out
    if tag_arg.strip().lower() == "all":
        return ["WRHU", "HAWC", "SPEV"]
    return [t.strip().upper() for t in tag_arg.split(",") if t.strip()]


def _no_llm_discovery(duration_sec: float) -> dict[str, Any]:
    return {
        "programs": [
            {
                "start_sec": 0.0,
                "end_sec": round(duration_sec, 1),
                "start_mmss": "00:00",
                "end_mmss": format_mmss(duration_sec),
                "show_name": "(LLM disabled)",
                "name_explicitly_stated": False,
                "host_name": "",
                "content_type": "unknown",
                "language": "",
                "genre_or_topic": "",
                "sports_details": "",
                "confidence": 0.0,
                "evidence_quotes": [],
                "reasoning": "Transcribed with --no-llm.",
            }
        ],
        "promo_schedule_clues": [],
    }


def run_audit_aircheck(args: argparse.Namespace) -> int:
    """Execute blind offline aircheck audit subcommand."""
    tag_map = parse_tag_map(args.tag_map)
    hour_filter = parse_hour_filter(args.hours)

    if args.file:
        parsed = parse_aircheck_filename(args.file)
        if parsed is None:
            st = args.file.stat()
            now_local = dt.datetime.fromtimestamp(st.st_mtime, tz=STATION_TZ)
            tag = resolve_tags_arg(args.tag, args.stream)[0]
            parsed = AircheckFile(
                path=args.file,
                mount=args.file.stem,
                stream_key=TAG_TO_STREAM.get(tag, "stream1"),
                tag=tag,
                start_local=now_local,
                start_utc=now_local.astimezone(UTC_TZ),
                tz_abbr=now_local.tzname() or "EST",
                size_bytes=st.st_size,
                mtime=st.st_mtime,
            )
        airchecks = [parsed]
    else:
        tags = resolve_tags_arg(args.tag, args.stream)
        if args.date:
            start_local = parse_local_dt(args.date, is_end=False)
            end_local = parse_local_dt(args.date, is_end=True)
        elif args.start and args.end:
            start_local = parse_local_dt(args.start, is_end=False)
            end_local = parse_local_dt(args.end, is_end=False)
        else:
            today = dt.datetime.now(STATION_TZ).date().isoformat()
            start_local = parse_local_dt(today, is_end=False)
            end_local = parse_local_dt(today, is_end=True)

        airchecks = discover_airchecks(
            args.archive_dir,
            tags=tags,
            start_local=start_local,
            end_local=end_local,
            hour_filter=hour_filter,
        )

    if not airchecks:
        print("No matching complete aircheck files found.", file=sys.stderr)
        return 1

    hint_roster = load_roster(args.hint_roster) if args.hint_roster else None
    lang = None if args.language == "auto" else args.language
    music_filter = build_music_filter(args.music_filter, args.yamnet_repo)
    music_filter_mode = "yamnet" if music_filter is not None else "off"
    asr_runner = None

    hourly_analyses: list[dict[str, Any]] = []
    total_files = len(airchecks)
    prefetch_workers = max(1, int(getattr(args, "prefetch_workers", 2) or 1))
    use_prefetch = (not getattr(args, "no_prefetch", False)) and args.strategy == "full" and total_files > 1
    checkpoint_every = max(0, int(getattr(args, "checkpoint_every", 6) or 0))

    def _is_cached_idx(i: int) -> Optional[dict[str, Any]]:
        it = airchecks[i]
        return load_cached_transcript(
            args.cache_dir,
            it.path,
            it.size_bytes,
            args.strategy,
            args.whisper_model,
            lang,
            music_filter_mode=music_filter_mode,
        )

    executor = concurrent.futures.ThreadPoolExecutor(max_workers=prefetch_workers) if use_prefetch else None
    pending_prefetch: dict[int, concurrent.futures.Future[Any]] = {}

    def _fill_prefetch_queue(min_index: int) -> None:
        if executor is None:
            return
        for j in range(min_index, total_files):
            if len(pending_prefetch) >= prefetch_workers:
                break
            if j not in pending_prefetch and _is_cached_idx(j) is None:
                pending_prefetch[j] = executor.submit(
                    prepare_full_audio_wav, airchecks[j].path
                )

    try:
        _fill_prefetch_queue(0)

        for idx, item in enumerate(airchecks, start=1):
            cur_i = idx - 1
            prefetch_tmp: Optional[tempfile.TemporaryDirectory[str]] = None

            try:
                cached = _is_cached_idx(cur_i)
                if cached is not None:
                    if cur_i in pending_prefetch:
                        fut = pending_prefetch.pop(cur_i)
                        if fut.done() and not fut.cancelled():
                            try:
                                _, _, _, _, extra_tmp = fut.result()
                                extra_tmp.cleanup()
                            except Exception:
                                pass
                        else:
                            fut.cancel()
                    _fill_prefetch_queue(cur_i + 1)
                    transcript = cached
                    dur_sec = float(transcript["duration_seconds"])
                    skip_pct = (
                        (transcript.get("music_skipped_seconds", 0.0) / dur_sec * 100.0)
                        if dur_sec > 0
                        else 0.0
                    )
                    asr_note = (
                        f"cache hit (lang={transcript.get('detected_language', 'unknown')}, "
                        f"music_skip={skip_pct:.0f}%)"
                    )
                else:
                    if asr_runner is None:
                        asr_runner = build_whisper_runner(
                            args.whisper_model, args.device, args.compute_type, args.batch_size
                        )

                    pre_decoded_full = None
                    if cur_i in pending_prefetch:
                        fut = pending_prefetch.pop(cur_i)
                        _fill_prefetch_queue(cur_i + 1)
                        wav_path, sil_sec, ff_elapsed, dur_sec, prefetch_tmp = fut.result()
                        pre_decoded_full = (wav_path, sil_sec, ff_elapsed)
                    else:
                        _fill_prefetch_queue(cur_i + 1)
                        dur_sec = probe_duration_seconds(item.path)

                    transcript, timings = transcribe_audio_file(
                        asr_runner,
                        item.path,
                        duration_sec=dur_sec,
                        strategy=args.strategy,
                        language=lang,
                        batch_size=args.batch_size,
                        music_filter=music_filter,
                        pre_decoded_full=pre_decoded_full,
                    )
                    save_cached_transcript(
                        args.cache_dir,
                        item.path,
                        item.size_bytes,
                        args.strategy,
                        args.whisper_model,
                        lang,
                        transcript,
                        music_filter_mode=music_filter_mode,
                    )
                    skip_pct = (
                        (transcript.get("music_skipped_seconds", 0.0) / dur_sec * 100.0)
                        if dur_sec > 0
                        else 0.0
                    )
                    yam_part = (
                        f" | yamnet {timings['yamnet_seconds']:.1f}s | music_skip {skip_pct:.0f}%"
                        if music_filter is not None
                        else ""
                    )
                    asr_note = (
                        f"ffmpeg {timings['ffmpeg_seconds']:.1f}s{yam_part} | "
                        f"asr {timings['asr_seconds']:.1f}s (lang={transcript.get('detected_language', 'unknown')})"
                    )

                slot_end_utc = item.start_utc + dt.timedelta(seconds=dur_sec)
                slot_end_local = slot_end_utc.astimezone(STATION_TZ)

                if args.no_llm:
                    discovery = _no_llm_discovery(dur_sec)
                    llm_s = 0.0
                else:
                    discovery, llm_s = discover_programs_blind(
                        args.ollama_url,
                        args.ollama_model,
                        item.tag,
                        item.start_local,
                        slot_end_local,
                        transcript,
                        hint_roster=hint_roster,
                    )

                print(
                    f"[{idx}/{total_files}] {item.start_local.strftime('%Y-%m-%d %H:%M %Z')} "
                    f"({item.path.name}) | {asr_note} | llm {llm_s:.1f}s",
                    file=sys.stderr,
                    flush=True,
                )

                hourly_analyses.append(
                    {
                        "source": str(item.path),
                        "tag": item.tag,
                        "stream_key": item.stream_key,
                        "window_local": (
                            f"{item.start_local.strftime('%Y-%m-%d %H:%M')}-"
                            f"{slot_end_local.strftime('%H:%M %Z')}"
                        ),
                        "start_utc": item.start_utc.isoformat(),
                        "end_utc": slot_end_utc.isoformat(),
                        "transcript": transcript,
                        "discovery": discovery,
                    }
                )
            except Exception as exc:
                print(
                    f"[ERROR] [{idx}/{total_files}] {item.path.name}: {exc}",
                    file=sys.stderr,
                    flush=True,
                )
                slot_end_utc = item.start_utc + dt.timedelta(hours=1)
                slot_end_local = slot_end_utc.astimezone(STATION_TZ)
                hourly_analyses.append(
                    {
                        "source": str(item.path),
                        "tag": item.tag,
                        "stream_key": item.stream_key,
                        "window_local": (
                            f"{item.start_local.strftime('%Y-%m-%d %H:%M')}-"
                            f"{slot_end_local.strftime('%H:%M %Z')}"
                        ),
                        "start_utc": item.start_utc.isoformat(),
                        "end_utc": slot_end_utc.isoformat(),
                        "error": str(exc),
                        "transcript": {
                            "duration_seconds": 3600.0,
                            "analyzed_seconds": 0.0,
                            "speech_seconds": 0.0,
                            "silence_seconds": 0.0,
                            "speech_ratio": 0.0,
                            "silence_ratio": 0.0,
                            "music_filter_used": music_filter_mode,
                            "music_skipped_seconds": 0.0,
                            "music_ratio": 0.0,
                            "speech_over_music_seconds": 0.0,
                            "crowd_seconds": 0.0,
                            "detected_language": "unknown",
                            "segments": [],
                        },
                        "discovery": {
                            "programs": [
                                {
                                    "start_sec": 0.0,
                                    "end_sec": 3600.0,
                                    "start_mmss": "00:00",
                                    "end_mmss": "60:00",
                                    "show_name": "Unreadable / Processing Error",
                                    "name_explicitly_stated": False,
                                    "host_name": "",
                                    "content_type": "unknown",
                                    "language": "",
                                    "genre_or_topic": "",
                                    "sports_details": "",
                                    "confidence": 0.0,
                                    "evidence_quotes": [],
                                    "reasoning": f"Error processing file: {exc}",
                                }
                            ],
                            "promo_schedule_clues": [],
                        },
                    }
                )
            finally:
                if prefetch_tmp is not None:
                    prefetch_tmp.cleanup()

            if checkpoint_every > 0 and (idx % checkpoint_every == 0) and (args.output_json or args.output_md):
                ckpt_report = {
                    "generated_at": dt.datetime.now(UTC_TZ).isoformat(),
                    "mode": "blind_aircheck",
                    "progress": f"{idx}/{total_files}",
                    "reconstructed_schedule": reconstruct_schedule_blind(hourly_analyses),
                    "promo_schedule_clues": aggregate_promo_clues(hourly_analyses),
                    "hourly_analyses": hourly_analyses,
                    "schedule_comparison": [],
                }
                write_outputs(ckpt_report, args.output_json, args.output_md, "WRHU Independent Audio Program Schedule")
    finally:
        for fut in pending_prefetch.values():
            try:
                if fut.done() and not fut.cancelled():
                    _, _, _, _, tmp_obj = fut.result()
                    tmp_obj.cleanup()
                else:
                    fut.cancel()
            except Exception:
                pass
        if executor is not None:
            executor.shutdown(wait=False)

    reconstructed = reconstruct_schedule_blind(hourly_analyses)
    promo_clues = aggregate_promo_clues(hourly_analyses)

    comparisons: list[dict[str, Any]] = []
    if args.compare_schedule and airchecks:
        win_start = min(a.start_utc for a in airchecks)
        win_end = max(a.start_utc for a in airchecks) + dt.timedelta(hours=2)
        schedule_events, _ = load_schedule(args.compare_schedule, tag_map, win_start, win_end)
        comparisons = compare_with_reference_schedule(
            reconstructed,
            schedule_events,
            args.ollama_url,
            args.ollama_model,
            use_llm=(not args.no_llm),
        )

    report = {
        "generated_at": dt.datetime.now(UTC_TZ).isoformat(),
        "mode": "blind_aircheck",
        "reconstructed_schedule": reconstructed,
        "promo_schedule_clues": promo_clues,
        "hourly_analyses": hourly_analyses,
        "schedule_comparison": comparisons,
    }

    print_console_summary(report)
    write_outputs(report, args.output_json, args.output_md, "WRHU Independent Audio Program Schedule")
    return 0


def run_check_live(args: argparse.Namespace) -> int:
    """Execute blind live stream check subcommand."""
    tag = args.tag.upper()
    stream_url = args.stream_url or DEFAULT_LIVE_URLS[tag]
    tag_map = parse_tag_map(args.tag_map)
    hint_roster = load_roster(args.hint_roster) if args.hint_roster else None
    lang = None if args.language == "auto" else args.language
    music_filter = build_music_filter(args.music_filter, args.yamnet_repo)
    asr_runner = build_whisper_runner(
        args.whisper_model, args.device, args.compute_type, args.batch_size
    )

    hourly_analyses: list[dict[str, Any]] = []
    while True:
        slot_start_utc = dt.datetime.now(UTC_TZ)
        with tempfile.TemporaryDirectory(prefix="wrhu_live_") as tmp_dir:
            clip_path = Path(tmp_dir) / "live_clip.wav"
            capture_live_stream(stream_url, args.duration, clip_path)
            slot_end_utc = dt.datetime.now(UTC_TZ)
            dur_sec = probe_duration_seconds(clip_path)
            transcript, timings = transcribe_audio_file(
                asr_runner,
                clip_path,
                duration_sec=dur_sec,
                strategy="full",
                language=lang,
                batch_size=args.batch_size,
                music_filter=music_filter,
            )

        slot_start_local = slot_start_utc.astimezone(STATION_TZ)
        slot_end_local = slot_end_utc.astimezone(STATION_TZ)

        if args.no_llm:
            discovery = _no_llm_discovery(dur_sec)
            llm_s = 0.0
        else:
            discovery, llm_s = discover_programs_blind(
                args.ollama_url,
                args.ollama_model,
                tag,
                slot_start_local,
                slot_end_local,
                transcript,
                hint_roster=hint_roster,
            )

        skip_pct = (
            (transcript.get("music_skipped_seconds", 0.0) / dur_sec * 100.0)
            if dur_sec > 0
            else 0.0
        )
        yam_part = (
            f" | yamnet {timings['yamnet_seconds']:.1f}s | music_skip {skip_pct:.0f}%"
            if music_filter is not None
            else ""
        )
        print(
            f"[live] {slot_start_local.strftime('%Y-%m-%d %H:%M:%S %Z')} ({tag}) | "
            f"ffmpeg {timings['ffmpeg_seconds']:.1f}s{yam_part} | asr {timings['asr_seconds']:.1f}s "
            f"(lang={transcript.get('detected_language', 'unknown')}) | llm {llm_s:.1f}s",
            file=sys.stderr,
        )

        hourly_analyses.append(
            {
                "source": stream_url,
                "tag": tag,
                "stream_key": TAG_TO_STREAM.get(tag, tag.lower()),
                "window_local": (
                    f"{slot_start_local.strftime('%Y-%m-%d %H:%M:%S')}-"
                    f"{slot_end_local.strftime('%H:%M:%S %Z')}"
                ),
                "start_utc": slot_start_utc.isoformat(),
                "end_utc": slot_end_utc.isoformat(),
                "transcript": transcript,
                "discovery": discovery,
            }
        )

        reconstructed = reconstruct_schedule_blind(hourly_analyses)
        promo_clues = aggregate_promo_clues(hourly_analyses)
        comparisons: list[dict[str, Any]] = []
        if args.compare_schedule:
            win_start = dt.datetime.fromisoformat(hourly_analyses[0]["start_utc"]) - dt.timedelta(hours=2)
            win_end = slot_end_utc + dt.timedelta(hours=2)
            schedule_events, _ = load_schedule(args.compare_schedule, tag_map, win_start, win_end)
            comparisons = compare_with_reference_schedule(
                reconstructed,
                schedule_events,
                args.ollama_url,
                args.ollama_model,
                use_llm=(not args.no_llm),
            )

        report = {
            "generated_at": dt.datetime.now(UTC_TZ).isoformat(),
            "mode": "blind_live",
            "reconstructed_schedule": reconstructed,
            "promo_schedule_clues": promo_clues,
            "hourly_analyses": hourly_analyses,
            "schedule_comparison": comparisons,
        }
        print_console_summary(report)
        write_outputs(report, args.output_json, args.output_md, "WRHU Live Independent Stream Audit")

        if args.interval <= 0:
            break
        time.sleep(args.interval)

    return 0


def main() -> int:
    parser = build_parser()
    args = parser.parse_args()
    if args.command == "audit-aircheck":
        return run_audit_aircheck(args)
    if args.command == "check-live":
        return run_check_live(args)
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
