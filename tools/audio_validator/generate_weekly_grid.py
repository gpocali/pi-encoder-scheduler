#!/usr/bin/env python3
"""
Generate a multi-week Day-of-Week x 24-Hour WRHU schedule comparison report.

Combines one or more blind audio audit JSON files (from audio_schedule_validator.py)
with an exported wrhu-scheduler01 JSON schedule to produce 7 x 24-hour tables
(Sunday through Saturday, 00:00-23:00 EST/EDT) with a dedicated Discrepancy
Analysis column and Executive Summary.
"""

from __future__ import annotations

import argparse
import datetime as dt
import json
import re
from pathlib import Path
from typing import Any, Optional

from audio_schedule_validator import STATION_TZ, UTC_TZ

DAYS_ORDER = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"]

UMBRELLA_KEYWORDS: dict[str, tuple[str, ...]] = {
    "classical music": (
        "classics from hofstra",
        "library of congress",
        "wolf trap",
        "grand teton",
        "grand tea time",
        "indianapolis on the air",
        "opera",
        "falstaff",
        "classical",
        "symphony",
        "orchestra",
    ),
    "italian music block": (
        "souvenir d italia",
        "sabato italiano",
        "viaggio nella memoria",
        "italian",
        "massimo ranieri",
        "chiacchierata",
    ),
    "irish music block": (
        "taste of ireland",
        "michael clark",
        "irish museum",
        "american born irish",
        "emerald fm",
        "how i spell ireland",
        "irish",
    ),
    "polka music": ("polka", "basha"),
    "newsline and information": (
        "let s talk pr",
        "community spotlight",
        "queerly informed",
        "broadway broadcast",
        "one world",
        "you can t take the sky",
        "voice of uniondale",
        "chapters network",
        "healthline",
        "inside the z suite",
        "indigenous peoples",
        "simply soulful",
        "calliope s corner",
        "firehouse",
        "well said",
        "all the ability",
        "league of our own",
        "asians on the air",
        "campus conversations",
        "newsline",
    ),
}

FRIDAY_SPORTS_TALK_SHOWS = ("offside trap", "pro take")

DIRECT_ALIASES: list[tuple[str, str]] = [
    ("airwave lab", "airwave laboratory"),
    ("rock n roll oasis", "rock and roll oasis"),
    ("rock n roll oasis", "classic rock oasis"),
    ("dr vince", "talk it out with dr vince"),
    ("hofstra morning wake up call", "morning wake up call"),
    ("alternative nation", "alt nation"),
    ("r and b serenade", "rhythm and blues serenade"),
]


def _norm(text: str) -> str:
    s = re.sub(r"\s*&\s*", " and ", text.lower())
    return re.sub(r"[^a-z0-9]+", " ", s).strip()


def _parse_dt(val: str, default_tz: dt.tzinfo = UTC_TZ) -> dt.datetime:
    s = val.strip()
    if s.endswith("Z"):
        s = s[:-1] + "+00:00"
    parsed = dt.datetime.fromisoformat(s)
    if parsed.tzinfo is None:
        return parsed.replace(tzinfo=default_tz)
    return parsed


def _week_sunday(d: dt.date) -> dt.date:
    # Python weekday(): Mon=0 .. Sat=5, Sun=6 -> (weekday + 1) % 7 gives days since Sunday.
    return d - dt.timedelta(days=(d.weekday() + 1) % 7)


def _format_week_label(week_num: int, sun_date: dt.date) -> str:
    sat_date = sun_date + dt.timedelta(days=6)
    if sun_date.month == sat_date.month:
        span = f"{sun_date.strftime('%b')} {sun_date.day}–{sat_date.day}"
    else:
        span = f"{sun_date.strftime('%b')} {sun_date.day}–{sat_date.strftime('%b')} {sat_date.day}"
    return f"Wk {week_num} ({span})"


def load_audit_slots(
    audit_paths: list[Path],
    tag: str,
) -> dict[tuple[dt.date, int], list[dict[str, Any]]]:
    """
    Map each (local_date, hour) -> list of discovered program segments clipped to that hour.
    """
    tag_upper = tag.upper()
    buckets: dict[tuple[dt.date, int], list[dict[str, Any]]] = {}

    for path in audit_paths:
        data = json.loads(path.read_text(encoding="utf-8"))
        for slot in data.get("hourly_analyses", []):
            if str(slot.get("tag", "")).upper() != tag_upper:
                continue
            if slot.get("error"):
                slot_start = _parse_dt(slot["start_utc"]).astimezone(STATION_TZ)
                key = (slot_start.date(), slot_start.hour)
                buckets.setdefault(key, []).append(
                    {
                        "show_name": "(processing error)",
                        "content_type": "unknown",
                        "host_name": "",
                        "start_min": 0,
                        "end_min": 60,
                        "dur_min": 60.0,
                        "is_error": True,
                    }
                )
                continue

            slot_start_utc = _parse_dt(slot["start_utc"]).astimezone(UTC_TZ)
            programs = slot.get("discovery", {}).get("programs") or []

            for prog in programs:
                p_start_local = (
                    slot_start_utc + dt.timedelta(seconds=float(prog.get("start_sec", 0.0)))
                ).astimezone(STATION_TZ)
                p_end_local = (
                    slot_start_utc + dt.timedelta(seconds=float(prog.get("end_sec", 3600.0)))
                ).astimezone(STATION_TZ)
                if p_end_local <= p_start_local:
                    continue

                # Walk every local hour touched by this program segment
                cur_hr = p_start_local.replace(minute=0, second=0, microsecond=0)
                while cur_hr < p_end_local:
                    nxt_hr = cur_hr + dt.timedelta(hours=1)
                    ov_s = max(p_start_local, cur_hr)
                    ov_e = min(p_end_local, nxt_hr)
                    dur_min = (ov_e - ov_s).total_seconds() / 60.0
                    if dur_min >= 0.5:
                        s_min = int((ov_s - cur_hr).total_seconds() // 60)
                        e_min = int(round((ov_e - cur_hr).total_seconds() / 60.0))
                        buckets.setdefault((cur_hr.date(), cur_hr.hour), []).append(
                            {
                                "show_name": str(prog.get("show_name") or "Unknown"),
                                "content_type": str(prog.get("content_type") or "unknown"),
                                "host_name": str(prog.get("host_name") or ""),
                                "start_min": s_min,
                                "end_min": min(60, max(s_min + 1, e_min)),
                                "dur_min": dur_min,
                                "is_error": False,
                            }
                        )
                    cur_hr = nxt_hr

    return buckets


def format_hour_audio_cell(
    segs: Optional[list[dict[str, Any]]],
    include_minutes: bool = True,
) -> tuple[str, list[dict[str, Any]]]:
    """
    Summarize an hour's audio segments into a concise label and filtered segment list.
    """
    if segs is None:
        return "(missing aircheck)", []

    # Drop short < 4m PSA/underwriting bridges when substantive programming exists
    substantive = [
        s for s in segs if not (s["content_type"] == "psa_underwriting" and s["dur_min"] < 4.0)
    ]
    if not substantive:
        substantive = list(segs)

    # Collapse consecutive identical show names within the same hour
    merged: list[dict[str, Any]] = []
    for s in sorted(substantive, key=lambda x: (x["start_min"], x["end_min"])):
        if merged and _norm(merged[-1]["show_name"]) == _norm(s["show_name"]):
            merged[-1]["end_min"] = max(merged[-1]["end_min"], s["end_min"])
            merged[-1]["dur_min"] += s["dur_min"]
        else:
            merged.append(dict(s))

    # Drop < 2m residual slivers at boundaries when another show has >= 15m in the hour
    has_major = any(m["dur_min"] >= 15.0 for m in merged)
    if has_major:
        merged = [m for m in merged if m["dur_min"] >= 2.0]

    if not merged:
        return "(no speech / music)", []

    if len(merged) == 1:
        return merged[0]["show_name"], merged

    parts = []
    for m in merged[:3]:
        if include_minutes:
            parts.append(f"{m['show_name']} ({m['start_min']:02d}–{m['end_min']:02d})")
        else:
            parts.append(m["show_name"])
    if len(merged) > 3:
        parts.append(f"+{len(merged) - 3} more")
    return " / ".join(parts), merged


def load_scheduler_buckets(
    schedule_path: Path,
) -> dict[tuple[dt.date, int], list[dict[str, Any]]]:
    """
    Map each (local_date, hour) -> list of scheduled events overlapping that hour.
    """
    raw = json.loads(schedule_path.read_text(encoding="utf-8"))
    events = raw["events"] if isinstance(raw, dict) and "events" in raw else raw

    buckets: dict[tuple[dt.date, int], list[dict[str, Any]]] = {}
    for ev in events:
        st_local = _parse_dt(ev["start_time"], default_tz=UTC_TZ).astimezone(STATION_TZ)
        en_local = _parse_dt(ev["end_time"], default_tz=UTC_TZ).astimezone(STATION_TZ)
        if en_local <= st_local:
            continue

        cur_hr = st_local.replace(minute=0, second=0, microsecond=0)
        while cur_hr < en_local:
            nxt_hr = cur_hr + dt.timedelta(hours=1)
            ov_s = max(st_local, cur_hr)
            ov_e = min(en_local, nxt_hr)
            dur_min = (ov_e - ov_s).total_seconds() / 60.0
            if dur_min >= 0.5:
                buckets.setdefault((cur_hr.date(), cur_hr.hour), []).append(
                    {
                        "id": ev.get("id"),
                        "event_name": str(ev.get("event_name") or ""),
                        "asset_name": str(ev.get("asset_name") or ""),
                        "priority": int(ev.get("priority", 0)),
                        "is_generated": bool(ev.get("is_generated", True)),
                        "start_min": int((ov_s - cur_hr).total_seconds() // 60),
                        "end_min": min(60, int(round((ov_e - cur_hr).total_seconds() / 60.0))),
                        "dur_min": dur_min,
                    }
                )
            cur_hr = nxt_hr

    return buckets


def _is_sports_name(norm_name: str) -> bool:
    return any(
        kw in norm_name
        for kw in ("islanders", "nets", "hofstra", "basketball", "hockey", "lacrosse", "baseball")
    )


def does_audio_match_scheduled(
    sched_name: str,
    audio_segs: list[dict[str, Any]],
) -> tuple[str, str]:
    """
    Compare a single hour's scheduled event name against observed audio segments.

    Returns (match_kind, detail_note) where match_kind is one of:
      'match' | 'umbrella' | 'sports_talk_umbrella' | 'mismatch' | 'missing_audio'
    """
    if not audio_segs:
        return "missing_audio", ""

    s_norm = _norm(sched_name)
    major_segs = [seg for seg in audio_segs if seg["dur_min"] >= 10.0] or audio_segs
    joined_audio = " ".join(_norm(seg["show_name"]) for seg in major_segs)

    # 1. Direct or aliased name match
    if s_norm and (s_norm in joined_audio or any(_norm(seg["show_name"]) in s_norm for seg in major_segs if len(_norm(seg["show_name"])) >= 4)):
        return "match", ""
    for a, b in DIRECT_ALIASES:
        if (a in s_norm and b in joined_audio) or (b in s_norm and a in joined_audio):
            return "match", ""

    # 2. Sports team/event match
    if _is_sports_name(s_norm):
        for seg in major_segs:
            an = _norm(seg["show_name"])
            if seg["content_type"] == "sports_live" or _is_sports_name(an):
                if ("islanders" in s_norm and "islanders" in an) or (
                    "nets" in s_norm and "nets" in an
                ) or ("hofstra" in s_norm and "hofstra" in an):
                    return "match", ""

    # 3. Umbrella show match
    for umbrella, keywords in UMBRELLA_KEYWORDS.items():
        if umbrella in s_norm:
            if umbrella == "newsline and information":
                if any(any(st in _norm(seg["show_name"]) for st in FRIDAY_SPORTS_TALK_SHOWS) for seg in major_segs):
                    return "sports_talk_umbrella", "Sports talk show aired under Newsline & Information graphic."
            if any(any(kw in _norm(seg["show_name"]) for kw in keywords) for seg in major_segs):
                return "umbrella", ""

    return "mismatch", ""


def analyze_day_hour_row(
    dow_name: str,
    hour: int,
    week_dates: list[dt.date],
    week_labels: list[str],
    sched_buckets: dict[tuple[dt.date, int], list[dict[str, Any]]],
    audio_buckets: dict[tuple[dt.date, int], list[dict[str, Any]]],
) -> dict[str, Any]:
    """Build one Day x Hour row across all weeks with automated discrepancy analysis."""
    # Determine baseline recurring schedule (from generated recurring events across the dates)
    recurring_names: list[str] = []
    recurring_assets: list[str] = []
    db_conflict = False
    one_off_notes: list[str] = []

    week_cells: list[str] = []
    week_statuses: list[str] = []
    observed_names_for_fix: list[str] = []

    for w_idx, d in enumerate(week_dates):
        key = (d, hour)
        s_evs = sched_buckets.get(key, [])
        a_raw = audio_buckets.get(key)
        cell_text, a_segs = format_hour_audio_cell(a_raw)
        week_cells.append(cell_text)

        # Check DB conflicts (multiple same-priority generated events covering >15m of same hour)
        gen_major = [e for e in s_evs if e["is_generated"] and e["dur_min"] >= 15.0]
        if len(gen_major) > 1:
            prios = [e["priority"] for e in gen_major]
            if prios.count(max(prios)) > 1:
                db_conflict = True

        # Determine winning scheduled event(s) for this specific date & hour
        if s_evs:
            # Prefer highest priority event covering >= 10m; note splits if any
            major_sched = [e for e in s_evs if e["dur_min"] >= 10.0] or s_evs
            for e in major_sched:
                if e["is_generated"] and e["event_name"] not in recurring_names:
                    recurring_names.append(e["event_name"])
                    recurring_assets.append(e["asset_name"] or "-")
                if not e["is_generated"]:
                    one_off_notes.append(f"{d.strftime('%m/%d')} sched `{e['event_name']}`")

            # Evaluate actual audio against the primary scheduled event(s) on this date
            if a_raw is None or (len(a_segs) == 1 and a_segs[0].get("is_error")):
                week_statuses.append("missing_audio")
            else:
                # Check if ANY major scheduled event on this date matches
                kinds = [does_audio_match_scheduled(e["event_name"], a_segs)[0] for e in major_sched]
                if "match" in kinds:
                    week_statuses.append("match")
                elif "umbrella" in kinds:
                    week_statuses.append("umbrella")
                elif "sports_talk_umbrella" in kinds:
                    week_statuses.append("sports_talk_umbrella")
                else:
                    week_statuses.append("mismatch")
                    for seg in a_segs:
                        if seg["dur_min"] >= 10.0:
                            observed_names_for_fix.append(seg["show_name"])
        else:
            if a_raw is None or (len(a_segs) == 1 and a_segs[0].get("is_error")):
                week_statuses.append("unscheduled_missing")
            else:
                week_statuses.append("unscheduled")
                for seg in a_segs:
                    if seg["dur_min"] >= 10.0:
                        observed_names_for_fix.append(seg["show_name"])

    # Summarize cross-week status & discrepancy explanation
    n_missing = sum(1 for st in week_statuses if st in ("missing_audio", "unscheduled_missing"))
    n_present = len(week_statuses) - n_missing
    n_sched_present = sum(
        1 for st in week_statuses if st in ("match", "umbrella", "sports_talk_umbrella", "mismatch")
    )
    n_match = sum(1 for st in week_statuses if st in ("match", "umbrella"))
    n_mismatch = sum(1 for st in week_statuses if st == "mismatch")
    n_unsched = sum(1 for st in week_statuses if st == "unscheduled")
    n_sports_talk = sum(1 for st in week_statuses if st == "sports_talk_umbrella")

    if recurring_names:
        sched_col = " / ".join(recurring_names)
        graphic_col = " / ".join(dict.fromkeys(recurring_assets))
    elif one_off_notes and n_unsched == 0:
        one_off_assets = [
            e["asset_name"]
            for d in week_dates
            for e in sched_buckets.get((d, hour), [])
            if e.get("asset_name")
        ]
        sched_col = f"Live Sports Preemption ({len(one_off_notes)}/{len(week_dates)} wks)"
        graphic_col = " / ".join(dict.fromkeys(one_off_assets)) or "-"
    elif one_off_notes:
        sched_col = "*(Unscheduled baseline)*"
        graphic_col = "`Default.jpg`"
    else:
        sched_col = "*(Unscheduled)*"
        graphic_col = "`Default.jpg`"

    if db_conflict:
        sched_col += " ⚠️ *(DB Conflict)*"

    has_live_sports_on_air = any(
        any(seg["content_type"] == "sports_live" and seg["dur_min"] >= 10.0 for seg in (audio_buckets.get((d, hour)) or []))
        for d in week_dates
    )
    has_one_off_sched = bool(one_off_notes)

    if db_conflict:
        status_label = "⚠️ DB Conflict"
        analysis = (
            f"Multiple priority-0 recurring series overlap ({sched_col}); "
            f"actual audio: {', '.join(dict.fromkeys(observed_names_for_fix)) or week_cells[-1]}."
        )
    elif not recurring_names and n_unsched > 0 and (not one_off_notes or n_unsched >= 2):
        status_label = "⚠️ Unscheduled (`Default.jpg`)"
        shows = ", ".join(dict.fromkeys(observed_names_for_fix)) or "automated/music"
        preempt = f" (1-wk preemption: {'; '.join(one_off_notes)})" if one_off_notes else ""
        analysis = (
            f"No recurring event scheduled ({n_unsched}/{len(week_dates)} wks); "
            f"`Default.jpg` shown while `{shows}` aired{preempt}."
        )
    elif n_present == 0:
        status_label = "ℹ️ Missing Airchecks"
        analysis = "Logger aircheck unavailable across weeks."
    elif n_mismatch == 0 and n_sports_talk == 0 and n_unsched == 0:
        if n_match == len(week_dates):
            if any(st == "umbrella" for st in week_statuses):
                status_label = "✅ Match (Umbrella)"
                analysis = "Consistent across all 3 weeks under umbrella graphic."
            else:
                status_label = "✅ Match"
                analysis = "Confirmed match across all 3 weeks."
        else:
            status_label = "✅ Match (Partial)"
            missing_wks = [week_labels[i] for i, st in enumerate(week_statuses) if st == "missing_audio"]
            analysis = f"Matched {n_match}/{n_present} available weeks (aircheck missing: {', '.join(missing_wks)})."
    elif n_unsched > 0 and n_match > 0 and n_mismatch == 0:
        status_label = "ℹ️ Unscheduled Earlier Wks"
        unsched_wks = [week_labels[i] for i, st in enumerate(week_statuses) if st == "unscheduled"]
        analysis = (
            f"Matched {n_match}/{n_sched_present} scheduled weeks; unscheduled (`Default.jpg`) in "
            f"{', '.join(unsched_wks)} before recurring series start/extension."
        )
    elif n_sports_talk > 0 and n_mismatch <= 1:
        status_label = "⚠️ Umbrella (Sports Talk)"
        extra = ""
        if n_mismatch == 1:
            diff_wks = [
                f"{week_dates[i].strftime('%m/%d')}: {week_cells[i]}"
                for i, st in enumerate(week_statuses)
                if st == "mismatch"
            ]
            extra = f" (Other week: {'; '.join(diff_wks)})"
        analysis = (
            f"Sports talk aired ({n_sports_talk}/{n_present} wks) under `News-and-Information.jpg`; "
            f"verify whether sports graphic is preferred{extra}."
        )
    elif n_mismatch >= 2 or (n_sched_present == 1 and n_mismatch == 1):
        status_label = f"❌ Systemic Mismatch ({n_mismatch}/{n_sched_present} wks)"
        top_actual = ", ".join(dict.fromkeys(observed_names_for_fix))
        analysis = (
            f"Recurring schedule bug: `{graphic_col}` displayed while `{top_actual}` aired "
            f"in {n_mismatch}/{n_sched_present} scheduled weeks."
        )
    elif has_live_sports_on_air or has_one_off_sched:
        status_label = "⚠️ Sports / One-Off Discrepancy"
        diff_wks = [
            f"{week_dates[i].strftime('%m/%d')}: {week_cells[i]}"
            for i, st in enumerate(week_statuses)
            if st == "mismatch"
        ]
        note_bits = []
        if one_off_notes:
            note_bits.append("Scheduled: " + "; ".join(one_off_notes))
        if diff_wks:
            note_bits.append("Audio mismatch on " + "; ".join(diff_wks))
        analysis = " | ".join(note_bits)
    else:
        status_label = "ℹ️ Holiday / One-Off Variance"
        diff_wks = [
            f"{week_dates[i].strftime('%m/%d')}: {week_cells[i]}"
            for i, st in enumerate(week_statuses)
            if st == "mismatch"
        ]
        analysis = (
            f"Matched {n_match}/{n_present} weeks; 1-week variance on {'; '.join(diff_wks)}."
        )

    return {
        "day": dow_name,
        "hour": hour,
        "hour_label": f"{hour:02d}:00–{(hour + 1) % 24:02d}:00" if hour < 23 else "23:00–24:00",
        "scheduled": sched_col,
        "graphic": graphic_col,
        "week_cells": week_cells,
        "week_statuses": week_statuses,
        "status": status_label,
        "analysis": analysis,
    }


def build_weekly_grid(
    audit_paths: list[Path],
    schedule_path: Path,
    tag: str = "WRHU",
) -> dict[str, Any]:
    """Build full 7 x 24 Day-by-Hour multi-week comparison structure."""
    audio_buckets = load_audit_slots(audit_paths, tag=tag)
    sched_buckets = load_scheduler_buckets(schedule_path)

    all_dates = sorted({d for (d, _h) in audio_buckets.keys()} | {d for (d, _h) in sched_buckets.keys()})
    weeks_map: dict[dt.date, list[dt.date]] = {}
    for d in all_dates:
        sun = _week_sunday(d)
        weeks_map.setdefault(sun, []).append(d)

    # Keep only complete or primary weeks that appear in the audit window
    audit_weeks = sorted({_week_sunday(d) for (d, _h) in audio_buckets.keys()})
    week_labels = [_format_week_label(i + 1, sun) for i, sun in enumerate(audit_weeks)]

    days_data: dict[str, list[dict[str, Any]]] = {}
    counts = {
        "total_slots": 0,
        "match": 0,
        "systemic_mismatch": 0,
        "unscheduled": 0,
        "db_conflict": 0,
        "sports_discrepancy": 0,
        "one_off_variance": 0,
        "sports_talk_umbrella": 0,
        "missing": 0,
    }

    for dow_idx, dow_name in enumerate(DAYS_ORDER):
        week_dates = [sun + dt.timedelta(days=dow_idx) for sun in audit_weeks]
        rows: list[dict[str, Any]] = []
        for hour in range(24):
            row = analyze_day_hour_row(
                dow_name, hour, week_dates, week_labels, sched_buckets, audio_buckets
            )
            rows.append(row)
            counts["total_slots"] += 1
            st = row["status"]
            if st.startswith("✅"):
                counts["match"] += 1
            elif st.startswith("❌"):
                counts["systemic_mismatch"] += 1
            elif "Unscheduled" in st:
                counts["unscheduled"] += 1
            elif "DB Conflict" in st:
                counts["db_conflict"] += 1
            elif "Sports / One-Off" in st:
                counts["sports_discrepancy"] += 1
            elif "Sports Talk" in st:
                counts["sports_talk_umbrella"] += 1
            elif "Variance" in st:
                counts["one_off_variance"] += 1
            else:
                counts["missing"] += 1

        days_data[dow_name] = rows

    return {
        "tag": tag.upper(),
        "weeks": [{"label": lbl, "sunday": sun.isoformat()} for lbl, sun in zip(week_labels, audit_weeks)],
        "counts": counts,
        "days": days_data,
    }


def render_grid_markdown(grid: dict[str, Any]) -> str:
    """Render 7 x 24 multi-week comparison report in Markdown."""
    weeks = grid["weeks"]
    counts = grid["counts"]
    week_headers = " | ".join(w["label"] for w in weeks)
    week_sep = "|".join("---" for _ in weeks)

    lines = [
        f"# {grid['tag']} 3-Week Program Schedule & Discrepancy Audit",
        "",
        f"Generated: {dt.datetime.now(STATION_TZ).strftime('%Y-%m-%d %H:%M:%S %Z')}  ",
        f"Weeks Audited: {', '.join(w['label'] for w in weeks)} (`168` weekly hour slots)",
        "",
        "## Executive Summary",
        "",
        f"- **Total Weekly Hour Slots (`7 × 24`):** `{counts['total_slots']}`",
        f"- **Consistent Matches (incl. umbrella blocks):** `{counts['match']}`",
        f"- **Confirmed Systemic Recurring Mismatches (`❌`):** `{counts['systemic_mismatch']}`",
        f"- **Unscheduled Gaps Falling Back to `Default.jpg` (`⚠️`):** `{counts['unscheduled']}`",
        f"- **Database Priority-0 Collisions (`⚠️`):** `{counts['db_conflict']}`",
        f"- **Live Sports / One-Off Sync Discrepancies (`⚠️`):** `{counts['sports_discrepancy']}`",
        f"- **Holiday / Single-Week Variances (`ℹ️`):** `{counts['one_off_variance']}`",
        f"- **Friday Sports Talk under Newsline Umbrella (`⚠️`):** `{counts['sports_talk_umbrella']}`",
        "",
        "### Flagged Discrepancy Summary (Actionable Items)",
        "",
        "| Day | Hour (EST) | Scheduled | Graphic | " + week_headers + " | Status | Discrepancy Analysis |",
        "|---|---|---|---|" + week_sep + "|---|---|",
    ]

    for dow_name in DAYS_ORDER:
        for row in grid["days"][dow_name]:
            if row["status"].startswith("✅"):
                continue
            w_cols = " | ".join(c.replace("|", "/") for c in row["week_cells"])
            lines.append(
                f"| {dow_name} | `{row['hour_label']}` | {row['scheduled']} | {row['graphic']} | "
                f"{w_cols} | {row['status']} | {row['analysis']} |"
            )

    lines.extend(["", "## Full Day-by-Hour Schedule Breakdown (Sunday–Saturday)", ""])

    for dow_name in DAYS_ORDER:
        lines.extend([
            f"### {dow_name}",
            "",
            "| Hour (EST) | Scheduled (`wrhu-scheduler01`) | Graphic | " + week_headers + " | Status | Discrepancy Analysis |",
            "|---|---|---|" + week_sep + "|---|---|",
        ])
        for row in grid["days"][dow_name]:
            w_cols = " | ".join(c.replace("|", "/") for c in row["week_cells"])
            lines.append(
                f"| `{row['hour_label']}` | {row['scheduled']} | {row['graphic']} | "
                f"{w_cols} | {row['status']} | {row['analysis']} |"
            )
        lines.append("")

    return "\n".join(lines)


def main() -> int:
    parser = argparse.ArgumentParser(description="Build multi-week Day x Hour WRHU schedule audit grid")
    parser.add_argument("--audits", nargs="+", type=Path, required=True, help="Blind audit JSON files")
    parser.add_argument("--schedule", type=Path, required=True, help="Exported scheduler JSON")
    parser.add_argument("--tag", default="WRHU")
    parser.add_argument("--output-md", type=Path, required=True)
    parser.add_argument("--output-json", type=Path)
    args = parser.parse_args()

    grid = build_weekly_grid(args.audits, args.schedule, tag=args.tag)
    md = render_grid_markdown(grid)
    args.output_md.parent.mkdir(parents=True, exist_ok=True)
    args.output_md.write_text(md, encoding="utf-8")
    if args.output_json:
        args.output_json.parent.mkdir(parents=True, exist_ok=True)
        args.output_json.write_text(json.dumps(grid, indent=2), encoding="utf-8")
    print(f"Wrote {args.output_md} ({grid['counts']})")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
