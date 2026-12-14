import datetime as dt
import json
import tempfile
import unittest
from pathlib import Path

from generate_weekly_grid import build_weekly_grid, render_grid_markdown
from audio_schedule_validator import (
    AircheckFile,
    STATION_TZ,
    UTC_TZ,
    aggregate_promo_clues,
    compute_analysis_windows,
    compute_speech_intervals_from_scores,
    deduplicate_airchecks,
    filter_whisper_hallucinations,
    find_schedule_context,
    load_cached_transcript,
    load_schedule,
    merge_speech_intervals,
    parse_aircheck_filename,
    parse_hour_filter,
    parse_silencedetect_stderr,
    reconstruct_schedule_blind,
    render_markdown_report,
    sanitize_blind_discovery_json,
    save_cached_transcript,
)


class AudioScheduleValidatorTests(unittest.TestCase):
    def test_parse_aircheck_filename_est_and_edt(self):
        p_est = Path("/mnt/wrhu-logger/stream1/2026/12/12/14/stream1-1_2026-12-12_14-00-00_EST.mp3")
        parsed_est = parse_aircheck_filename(p_est, size_bytes=50_000_000, mtime=1_700_000_000.0)
        self.assertIsNotNone(parsed_est)
        self.assertEqual(parsed_est.stream_key, "stream1")
        self.assertEqual(parsed_est.tag, "WRHU")
        self.assertEqual(parsed_est.start_local.hour, 14)
        self.assertEqual(parsed_est.start_utc.hour, 19)

        p_edt = Path("/mnt/wrhu-logger/stream2/2026/07/10/14/stream2-2_2026-07-10_14-00-00_EDT.mp3")
        parsed_edt = parse_aircheck_filename(p_edt, size_bytes=45_000_000, mtime=1_700_000_000.0)
        self.assertIsNotNone(parsed_edt)
        self.assertEqual(parsed_edt.stream_key, "stream2")
        self.assertEqual(parsed_edt.tag, "HAWC")
        self.assertEqual(parsed_edt.start_local.hour, 14)
        self.assertEqual(parsed_edt.start_utc.hour, 18)

    def test_deduplicate_airchecks_picks_largest_and_skips_in_progress(self):
        now = 2_000_000.0
        base_est = dt.datetime(2026, 12, 12, 14, 0, tzinfo=STATION_TZ)
        base_utc = base_est.astimezone(UTC_TZ)

        entries = [
            AircheckFile(
                path=Path("stream1-1_2026-12-12_14-00-00_EST.mp3"),
                mount="stream1-1",
                stream_key="stream1",
                tag="WRHU",
                start_local=base_est,
                start_utc=base_utc,
                tz_abbr="EST",
                size_bytes=57_591_597,
                mtime=now - 3600,
            ),
            AircheckFile(
                path=Path("stream1-2_2026-12-12_14-00-00_EST.mp3"),
                mount="stream1-2",
                stream_key="stream1",
                tag="WRHU",
                start_local=base_est,
                start_utc=base_utc,
                tz_abbr="EST",
                size_bytes=57_587_373,
                mtime=now - 3600,
            ),
            AircheckFile(
                path=Path("stream1-1_2026-12-12_15-00-00_EST.mp3"),
                mount="stream1-1",
                stream_key="stream1",
                tag="WRHU",
                start_local=base_est + dt.timedelta(hours=1),
                start_utc=base_utc + dt.timedelta(hours=1),
                tz_abbr="EST",
                size_bytes=1_000_000,
                mtime=now - 15,
            ),
        ]

        winners = deduplicate_airchecks(entries, now_ts=now, min_age_seconds=90)
        self.assertEqual(len(winners), 1)
        self.assertEqual(winners[0].path.name, "stream1-1_2026-12-12_14-00-00_EST.mp3")

    def test_deduplicate_airchecks_suppresses_mid_hour_restart_fragments(self):
        now = 2_000_000.0
        h14_est = dt.datetime(2026, 12, 8, 14, 0, tzinfo=STATION_TZ)
        h14_frag = dt.datetime(2026, 12, 8, 14, 25, tzinfo=STATION_TZ)
        h15_est = dt.datetime(2026, 12, 8, 15, 0, tzinfo=STATION_TZ)
        h15_second_half = dt.datetime(2026, 12, 8, 15, 30, tzinfo=STATION_TZ)

        entries = [
            # Hour 14: stream1-1 is complete 57.6 MB, stream1-2 restarted mid-hour at 14:25 (33 MB)
            AircheckFile(
                path=Path("stream1-1_2026-12-08_14-00-00_EST.mp3"),
                mount="stream1-1",
                stream_key="stream1",
                tag="WRHU",
                start_local=h14_est,
                start_utc=h14_est.astimezone(UTC_TZ),
                tz_abbr="EST",
                size_bytes=57_600_000,
                mtime=now - 3600,
            ),
            AircheckFile(
                path=Path("stream1-2_2026-12-08_14-25-00_EST.mp3"),
                mount="stream1-2",
                stream_key="stream1",
                tag="WRHU",
                start_local=h14_frag,
                start_utc=h14_frag.astimezone(UTC_TZ),
                tz_abbr="EST",
                size_bytes=33_000_000,
                mtime=now - 3600,
            ),
            # Hour 15: BOTH encoders split the hour (<45 MB each) -> keep both halves
            AircheckFile(
                path=Path("stream1-1_2026-12-08_15-00-00_EST.mp3"),
                mount="stream1-1",
                stream_key="stream1",
                tag="WRHU",
                start_local=h15_est,
                start_utc=h15_est.astimezone(UTC_TZ),
                tz_abbr="EST",
                size_bytes=28_000_000,
                mtime=now - 3600,
            ),
            AircheckFile(
                path=Path("stream1-1_2026-12-08_15-30-00_EST.mp3"),
                mount="stream1-1",
                stream_key="stream1",
                tag="WRHU",
                start_local=h15_second_half,
                start_utc=h15_second_half.astimezone(UTC_TZ),
                tz_abbr="EST",
                size_bytes=29_000_000,
                mtime=now - 3600,
            ),
        ]

        winners = deduplicate_airchecks(entries, now_ts=now, min_age_seconds=90)
        self.assertEqual(
            [w.path.name for w in winners],
            [
                "stream1-1_2026-12-08_14-00-00_EST.mp3",
                "stream1-1_2026-12-08_15-00-00_EST.mp3",
                "stream1-1_2026-12-08_15-30-00_EST.mp3",
            ],
        )

    def test_deduplicate_airchecks_filters_crash_loop_and_overlapping_fragments(self):
        now = 2_000_000.0
        base = dt.datetime(2026, 12, 4, 14, 0, tzinfo=STATION_TZ)

        def _af(name: str, minute: int, sec: int, size_bytes: int) -> AircheckFile:
            st = base + dt.timedelta(minutes=minute, seconds=sec)
            return AircheckFile(
                path=Path(name),
                mount=name.split("_")[0],
                stream_key="stream1",
                tag="WRHU",
                start_local=st,
                start_utc=st.astimezone(UTC_TZ),
                tz_abbr="EST",
                size_bytes=size_bytes,
                mtime=now - 3600,
            )

        entries = [
            _af("stream1-1_2026-12-04_14-16-44_EST.mp3", 16, 44, 24_000),
            _af("stream1-2_2026-12-04_14-19-31_EST.mp3", 19, 31, 1_197),
            _af("stream1-2_2026-12-04_14-00-00_EST.mp3", 0, 0, 18_000_000),
            _af("stream1-1_2026-12-04_14-00-00_EST.mp3", 0, 0, 15_000_000),
            _af("stream1-1_2026-12-04_14-16-50_EST.mp3", 16, 50, 12_000_000),
            _af("stream1-2_2026-12-04_14-19-37_EST.mp3", 19, 37, 9_000_000),
            _af("stream1-2_2026-12-04_14-30-20_EST.mp3", 30, 20, 28_000_000),
            _af("stream1-1_2026-12-04_14-30-23_EST.mp3", 30, 23, 11_000_000),
            _af("stream1-1_2026-12-04_14-43-01_EST.mp3", 43, 1, 16_000_000),
        ]
        winners = deduplicate_airchecks(entries, now_ts=now, min_age_seconds=90)
        self.assertEqual(
            [w.path.name for w in winners],
            [
                "stream1-2_2026-12-04_14-00-00_EST.mp3",
                "stream1-1_2026-12-04_14-16-50_EST.mp3",
                "stream1-2_2026-12-04_14-30-20_EST.mp3",
            ],
        )

    def test_generate_weekly_grid_detects_umbrella_systemic_and_missing(self):
        audit_payload = {
            "hourly_analyses": [
                {
                    "tag": "WRHU",
                    "start_utc": "2026-11-29T11:00:00+00:00",
                    "discovery": {
                        "programs": [
                            {"start_sec": 0.0, "end_sec": 3600.0, "show_name": "Classics from Hofstra", "content_type": "cultural_ethnic", "host_name": "Eric Baum"}
                        ]
                    },
                },
                {
                    "tag": "WRHU",
                    "start_utc": "2026-12-06T11:00:00+00:00",
                    "discovery": {
                        "programs": [
                            {"start_sec": 0.0, "end_sec": 3600.0, "show_name": "Verdi Falstaff Opera", "content_type": "cultural_ethnic", "host_name": ""}
                        ]
                    },
                },
                {
                    "tag": "WRHU",
                    "start_utc": "2026-11-30T12:00:00+00:00",
                    "discovery": {
                        "programs": [
                            {"start_sec": 0.0, "end_sec": 3600.0, "show_name": "You Can't Take the Sky", "content_type": "talk_news", "host_name": ""}
                        ]
                    },
                },
                {
                    "tag": "WRHU",
                    "start_utc": "2026-12-07T12:00:00+00:00",
                    "discovery": {
                        "programs": [
                            {"start_sec": 0.0, "end_sec": 3600.0, "show_name": "Let's Talk PR and More", "content_type": "talk_news", "host_name": ""}
                        ]
                    },
                },
            ]
        }
        sched_payload = {
            "events": [
                {
                    "id": "r1",
                    "event_name": "Classical Music",
                    "asset_name": "Classical-Music.jpg",
                    "start_time": "2026-11-29 11:00:00",
                    "end_time": "2026-11-29 12:00:00",
                    "priority": 0,
                    "is_generated": True,
                },
                {
                    "id": "r2",
                    "event_name": "Classical Music",
                    "asset_name": "Classical-Music.jpg",
                    "start_time": "2026-12-06 11:00:00",
                    "end_time": "2026-12-06 12:00:00",
                    "priority": 0,
                    "is_generated": True,
                },
                {
                    "id": "r3",
                    "event_name": "Hofstra Morning Wake-up Call",
                    "asset_name": "HWMC.jpg",
                    "start_time": "2026-11-30 12:00:00",
                    "end_time": "2026-11-30 13:00:00",
                    "priority": 0,
                    "is_generated": True,
                },
                {
                    "id": "r4",
                    "event_name": "Hofstra Morning Wake-up Call",
                    "asset_name": "HWMC.jpg",
                    "start_time": "2026-12-07 12:00:00",
                    "end_time": "2026-12-07 13:00:00",
                    "priority": 0,
                    "is_generated": True,
                },
            ]
        }
        with tempfile.TemporaryDirectory() as tmp:
            a_path = Path(tmp) / "audit.json"
            s_path = Path(tmp) / "sched.json"
            a_path.write_text(json.dumps(audit_payload), encoding="utf-8")
            s_path.write_text(json.dumps(sched_payload), encoding="utf-8")
            grid = build_weekly_grid([a_path], s_path, tag="WRHU")
            md = render_grid_markdown(grid)

        self.assertEqual(len(grid["days"]), 7)
        self.assertEqual(grid["counts"]["total_slots"], 168)
        sun_06 = grid["days"]["Sunday"][6]
        mon_07 = grid["days"]["Monday"][7]
        sun_08 = grid["days"]["Sunday"][8]
        self.assertTrue(sun_06["status"].startswith("✅"))
        self.assertTrue(mon_07["status"].startswith("❌"))
        self.assertIn("Missing Airchecks", sun_08["status"])
        self.assertIn("## Full Day-by-Hour Schedule Breakdown", md)

    def test_render_markdown_report_groups_weekly_schedule_by_day(self):
        sun_utc = dt.datetime(2026, 12, 6, 15, 0, tzinfo=UTC_TZ)  # 10:00 EST Sunday
        mon_utc = dt.datetime(2026, 12, 7, 13, 0, tzinfo=UTC_TZ)  # 08:00 EST Monday
        report = {
            "reconstructed_schedule": [
                {
                    "tag": "WRHU",
                    "window_local": "2026-12-06 10:00-12:00 EST",
                    "start_utc": sun_utc.isoformat(),
                    "end_utc": (sun_utc + dt.timedelta(hours=2)).isoformat(),
                    "duration_minutes": 120.0,
                    "show_name": "Souvenir d'Italia",
                    "name_explicitly_stated": True,
                    "host_name": "Host Sun",
                    "content_type": "cultural_ethnic",
                    "language": "it",
                    "confidence": 0.95,
                },
                {
                    "tag": "WRHU",
                    "window_local": "2026-12-07 08:00-09:00 EST",
                    "start_utc": mon_utc.isoformat(),
                    "end_utc": (mon_utc + dt.timedelta(hours=1)).isoformat(),
                    "duration_minutes": 60.0,
                    "show_name": "Morning Wake Up Call",
                    "name_explicitly_stated": True,
                    "host_name": "News Team",
                    "content_type": "talk_news",
                    "language": "en",
                    "confidence": 1.0,
                },
            ],
            "promo_schedule_clues": [],
            "hourly_analyses": [],
            "schedule_comparison": [],
        }
        md = render_markdown_report(report, "WRHU Weekly Audit")
        self.assertIn("## Independently Reconstructed Weekly Program Schedule", md)
        self.assertIn("### Sunday, 2026-12-06", md)
        self.assertIn("### Monday, 2026-12-07", md)
        self.assertIn("| 10:00-12:00 EST | WRHU | 120.0m | Souvenir d'Italia |", md)
        self.assertIn("| 08:00-09:00 EST | WRHU | 60.0m | Morning Wake Up Call |", md)

    def test_load_scheduler_export_and_priority_preemption(self):
        export_data = [
            {
                "id": 1,
                "event_name": "Regular Music Block",
                "start_time": "2026-12-12 18:00:00",
                "end_time": "2026-12-12 21:00:00",
                "asset_id": 1,
                "priority": 0,
                "tag_ids": [1],
            },
            {
                "id": 2,
                "event_name": "Hofstra Men's Basketball",
                "start_time": "2026-12-12 19:00:00",
                "end_time": "2026-12-12 20:30:00",
                "asset_id": 2,
                "priority": 2,
                "tag_ids": [1, 2],
            },
        ]
        with tempfile.TemporaryDirectory() as tmp:
            sched_path = Path(tmp) / "export.json"
            sched_path.write_text(json.dumps(export_data), encoding="utf-8")

            events, _roster = load_schedule(
                sched_path,
                tag_map={1: "WRHU", 2: "HAWC"},
                window_start_utc=dt.datetime(2026, 12, 12, 18, 0, tzinfo=UTC_TZ),
                window_end_utc=dt.datetime(2026, 12, 12, 22, 0, tzinfo=UTC_TZ),
            )

        slot_start = dt.datetime(2026, 12, 12, 19, 0, tzinfo=UTC_TZ)
        slot_end = dt.datetime(2026, 12, 12, 20, 0, tzinfo=UTC_TZ)
        ctx = find_schedule_context(slot_start, slot_end, "WRHU", events)
        self.assertEqual([e["event_name"] for e in ctx["scheduled"]], ["Hofstra Men's Basketball"])
        self.assertEqual(ctx["previous"]["event_name"], "Regular Music Block")
        self.assertEqual(ctx["next"]["event_name"], "Regular Music Block")

    def test_load_weekly_schedule_and_overnight_wrap(self):
        weekly = {
            "timezone": "America/New_York",
            "shows": [
                {
                    "name": "Late Night Mix",
                    "host": "DJ Night",
                    "tag": "WRHU",
                    "days": ["Sat"],
                    "start": "23:00",
                    "end": "01:00",
                    "type": "music",
                }
            ],
        }
        with tempfile.TemporaryDirectory() as tmp:
            sched_path = Path(tmp) / "weekly.json"
            sched_path.write_text(json.dumps(weekly), encoding="utf-8")

            events, _roster = load_schedule(
                sched_path,
                tag_map={1: "WRHU"},
                window_start_utc=dt.datetime(2026, 12, 13, 3, 0, tzinfo=UTC_TZ),
                window_end_utc=dt.datetime(2026, 12, 13, 7, 0, tzinfo=UTC_TZ),
            )

        self.assertEqual(len(events), 1)
        self.assertEqual(events[0].start_utc, dt.datetime(2026, 12, 13, 4, 0, tzinfo=UTC_TZ))
        self.assertEqual(events[0].end_utc, dt.datetime(2026, 12, 13, 6, 0, tzinfo=UTC_TZ))

    def test_compute_analysis_windows(self):
        pri_short, fb_short = compute_analysis_windows(600.0, "smart")
        self.assertEqual(pri_short, [(0.0, 600.0)])
        self.assertEqual(fb_short, [])

        pri_hour, fb_hour = compute_analysis_windows(3600.0, "smart")
        self.assertEqual(pri_hour, [(0.0, 360.0), (1680.0, 1920.0), (3300.0, 3600.0)])
        self.assertEqual(fb_hour, [(720.0, 1080.0), (2400.0, 2760.0)])

        pri_full, fb_full = compute_analysis_windows(3600.0, "full")
        self.assertEqual(pri_full, [(0.0, 3600.0)])
        self.assertEqual(fb_full, [])

    def test_parse_silencedetect_stderr(self):
        stderr = (
            "[silencedetect @ 0x1] silence_start: 10.5\n"
            "[silencedetect @ 0x1] silence_end: 15.0 | silence_duration: 4.5\n"
            "[silencedetect @ 0x1] silence_start: 50.0\n"
        )
        self.assertAlmostEqual(parse_silencedetect_stderr(stderr, 60.0), 14.5, places=2)

    def test_yamnet_score_filtering_and_interval_merging(self):
        # 5 frames: [speech, narration, conversation, music, singing, cheering, crowd]
        idx = {
            "speech": 0,
            "narration": 1,
            "conversation": 2,
            "music": 3,
            "singing": 4,
            "cheering": 5,
            "crowd": 6,
        }
        scores = [
            [0.85, 0.0, 0.0, 0.45, 0.02, 0.0, 0.0],   # Frame 0 (0.00-0.96): Promo over music bed -> KEEP, music_bed=True
            [0.90, 0.0, 0.0, 0.40, 0.0, 0.0, 0.0],    # Frame 1 (0.48-1.44): Promo over music bed -> KEEP, music_bed=True
            [0.05, 0.0, 0.0, 0.92, 0.0, 0.0, 0.0],    # Frame 2 (0.96-1.92): Pure instrumental song -> SKIP
            [0.35, 0.0, 0.0, 0.85, 0.70, 0.0, 0.0],   # Frame 3 (1.44-2.40): Singing over music -> SKIP
            [0.80, 0.0, 0.0, 0.05, 0.0, 0.40, 0.0],   # Frame 4 (1.92-2.88): Clean speech + crowd -> KEEP, music_bed=False
        ]
        ivs, totals = compute_speech_intervals_from_scores(
            scores, idx, chunk_offset_sec=10.0, chunk_duration_sec=3.0, hop_sec=0.48, window_sec=0.96
        )
        self.assertEqual(len(ivs), 3)
        self.assertTrue(ivs[0]["music_bed"])
        self.assertTrue(ivs[1]["music_bed"])
        self.assertFalse(ivs[2]["music_bed"])
        self.assertGreater(totals["music_only_seconds"], 0.9)
        self.assertGreater(totals["speech_over_music_seconds"], 0.9)
        self.assertGreater(totals["crowd_seconds"], 0.4)

        # Merging with pad/gap and dropping <1s blip
        merged = merge_speech_intervals(
            [
                {"start": 10.0, "end": 12.0, "music_bed": True},
                {"start": 14.0, "end": 16.0, "music_bed": True},
                {"start": 50.0, "end": 50.2, "music_bed": False},
            ],
            duration_sec=60.0,
            pad_sec=0.2,
            merge_gap_sec=4.0,
            min_clip_sec=1.0,
        )
        self.assertEqual(len(merged), 1)
        self.assertAlmostEqual(merged[0]["start"], 9.8, places=2)
        self.assertAlmostEqual(merged[0]["end"], 16.2, places=2)
        self.assertTrue(merged[0]["music_bed"])

    def test_filter_whisper_hallucinations(self):
        segs = [
            {"start": 0.0, "end": 3.0, "timestamp": "00:00", "text": "You are listening to WRHU."},
            {"start": 10.0, "end": 12.0, "timestamp": "00:10", "text": "Sous-titrage ST' 501"},
            {"start": 20.0, "end": 22.0, "timestamp": "00:20", "text": "Thank you for watching!"},
            {"start": 22.0, "end": 23.0, "timestamp": "00:22", "text": "Продолжение следует..."},
            {"start": 25.0, "end": 26.0, "timestamp": "00:25", "text": "♪ ♪ ..."},
            {"start": 30.0, "end": 34.0, "timestamp": "00:30", "text": "Welcome back to Sabato Italiano."},
        ]
        filtered = filter_whisper_hallucinations(segs)
        self.assertEqual(
            [s["text"] for s in filtered],
            ["You are listening to WRHU.", "Welcome back to Sabato Italiano."],
        )

    def test_sanitize_blind_discovery_json_with_promo_clues_and_legacy_fallback(self):
        raw = """```json
        {
          "programs": [
            {
              "start_mmss": "00:00",
              "end_mmss": "60:00",
              "show_name": "A Taste of Ireland",
              "name_explicitly_stated": true,
              "host_name": "Jimmy Walsh",
              "content_type": "live_dj_music",
              "language": "en",
              "genre_or_topic": "Irish music",
              "confidence": 0.95,
              "evidence_quotes": ["You are listening to A Taste of Ireland"]
            }
          ],
          "promo_schedule_clues": [
            {
              "show_name": "Morning Wake Up Call",
              "mentioned_days": "Mon-Thu",
              "mentioned_time": "08:00-09:00",
              "channel": "WRHU",
              "promo_type": "recurring_show",
              "timestamp": "58:30",
              "quote": "Monday through Thursday mornings from 8 to 9 only on 88.7 FM WRHU"
            }
          ]
        }
        ```"""
        parsed = sanitize_blind_discovery_json(raw, 3600.0)
        self.assertEqual(len(parsed["programs"]), 1)
        self.assertEqual(parsed["programs"][0]["show_name"], "A Taste of Ireland")
        self.assertEqual(len(parsed["promo_schedule_clues"]), 1)
        self.assertEqual(parsed["promo_schedule_clues"][0]["show_name"], "Morning Wake Up Call")
        self.assertEqual(parsed["promo_schedule_clues"][0]["mentioned_days"], "Mon-Thu")

        legacy = '{"programs": [], "promos_ignored": ["NY Islanders tonight at 7"]}'
        parsed_legacy = sanitize_blind_discovery_json(legacy, 3600.0)
        self.assertEqual(len(parsed_legacy["promo_schedule_clues"]), 1)
        self.assertEqual(parsed_legacy["promo_schedule_clues"][0]["show_name"], "NY Islanders tonight at 7")

    def test_aggregate_promo_clues_deduplicates(self):
        hourly = [
            {
                "tag": "WRHU",
                "window_local": "2026-12-12 14:00-15:00 EST",
                "discovery": {
                    "promo_schedule_clues": [
                        {
                            "show_name": "Morning Wake Up Call",
                            "mentioned_days": "Mon-Thu",
                            "mentioned_time": "8:00-9:00",
                            "channel": "WRHU",
                            "promo_type": "recurring_show",
                            "timestamp": "58:30",
                            "quote": "Quote 1",
                        }
                    ]
                },
            },
            {
                "tag": "WRHU",
                "window_local": "2026-12-12 15:00-16:00 EST",
                "discovery": {
                    "promo_schedule_clues": [
                        {
                            "show_name": "Morning Wake Up Call!",
                            "mentioned_days": "Mon Thu",
                            "mentioned_time": "8:00 9:00",
                            "channel": "unknown",
                            "promo_type": "recurring_show",
                            "timestamp": "01:20",
                            "quote": "Quote 2",
                        }
                    ]
                },
            },
        ]
        agg = aggregate_promo_clues(hourly)
        self.assertEqual(len(agg), 1)
        self.assertEqual(agg[0]["seen_count"], 2)
        self.assertEqual(agg[0]["channel"], "WRHU")
        self.assertEqual(agg[0]["quotes"], ["Quote 1", "Quote 2"])

    def test_reconstruct_schedule_blind_stitches_and_splits(self):
        h13_utc = dt.datetime(2026, 12, 12, 18, 0, tzinfo=UTC_TZ)
        h14_utc = dt.datetime(2026, 12, 12, 19, 0, tzinfo=UTC_TZ)
        h15_utc = dt.datetime(2026, 12, 12, 20, 0, tzinfo=UTC_TZ)

        hourly = [
            {
                "source": "h13.mp3",
                "tag": "WRHU",
                "start_utc": h13_utc.isoformat(),
                "transcript": {"duration_seconds": 3600.0},
                "discovery": {
                    "programs": [
                        {
                            "start_sec": 0.0,
                            "end_sec": 3600.0,
                            "show_name": "Sabato Italiano",
                            "name_explicitly_stated": True,
                            "host_name": "Josephine",
                            "content_type": "cultural_ethnic",
                            "language": "it",
                            "genre_or_topic": "Italian heritage",
                            "sports_details": "",
                            "confidence": 0.9,
                            "evidence_quotes": ["da Sabato Italiano"],
                        }
                    ]
                },
            },
            {
                "source": "h14.mp3",
                "tag": "WRHU",
                "start_utc": h14_utc.isoformat(),
                "transcript": {"duration_seconds": 3600.0},
                "discovery": {
                    "programs": [
                        {
                            "start_sec": 0.0,
                            "end_sec": 300.0,
                            "show_name": "Unnamed Italian Continuation",
                            "name_explicitly_stated": False,
                            "host_name": "Josephine",
                            "content_type": "cultural_ethnic",
                            "language": "it",
                            "genre_or_topic": "Italian heritage",
                            "sports_details": "",
                            "confidence": 0.75,
                            "evidence_quotes": ["Thank you"],
                        },
                        {
                            "start_sec": 300.0,
                            "end_sec": 3600.0,
                            "show_name": "A Taste of Ireland",
                            "name_explicitly_stated": True,
                            "host_name": "Jimmy Walsh",
                            "content_type": "live_dj_music",
                            "language": "en",
                            "genre_or_topic": "Irish music",
                            "sports_details": "",
                            "confidence": 0.95,
                            "evidence_quotes": ["listening to A Taste of Ireland"],
                        },
                    ]
                },
            },
            {
                "source": "h15.mp3",
                "tag": "WRHU",
                "start_utc": h15_utc.isoformat(),
                "transcript": {"duration_seconds": 3600.0},
                "discovery": {
                    "programs": [
                        {
                            "start_sec": 0.0,
                            "end_sec": 3600.0,
                            "show_name": "Michael Clark's Irish Museum Radio Hour",
                            "name_explicitly_stated": True,
                            "host_name": "Michael Clark",
                            "content_type": "cultural_ethnic",
                            "language": "en",
                            "genre_or_topic": "Irish music",
                            "sports_details": "",
                            "confidence": 1.0,
                            "evidence_quotes": ["Michael Clark's Irish Museum Radio Hour"],
                        }
                    ]
                },
            },
        ]

        reconstructed = reconstruct_schedule_blind(hourly)
        self.assertEqual(len(reconstructed), 3)
        self.assertEqual(reconstructed[0]["show_name"], "Sabato Italiano")
        self.assertEqual(reconstructed[0]["duration_minutes"], 65.0)
        self.assertEqual(reconstructed[0]["source_files"], ["h13.mp3", "h14.mp3"])
        self.assertEqual(reconstructed[1]["show_name"], "A Taste of Ireland")
        self.assertEqual(reconstructed[1]["duration_minutes"], 55.0)
        self.assertEqual(reconstructed[2]["show_name"], "Michael Clark's Irish Museum Radio Hour")

    def test_transcript_cache_hit_and_invalidation(self):
        with tempfile.TemporaryDirectory() as tmp:
            cache_dir = Path(tmp)
            audio_path = Path("/mnt/wrhu-logger/stream1/2026/12/12/13/stream1-1_2026-12-12_13-00-00_EST.mp3")
            sample = {"duration_seconds": 3600.0, "segments": []}
            save_cached_transcript(
                cache_dir, audio_path, 12345, "full", "large-v3-turbo", None, sample, music_filter_mode="yamnet"
            )
            hit = load_cached_transcript(
                cache_dir, audio_path, 12345, "full", "large-v3-turbo", None, music_filter_mode="yamnet"
            )
            self.assertEqual(hit, sample)

            miss_size = load_cached_transcript(
                cache_dir, audio_path, 99999, "full", "large-v3-turbo", None, music_filter_mode="yamnet"
            )
            self.assertIsNone(miss_size)

            miss_model = load_cached_transcript(
                cache_dir, audio_path, 12345, "full", "medium", None, music_filter_mode="yamnet"
            )
            self.assertIsNone(miss_model)

            miss_filter = load_cached_transcript(
                cache_dir, audio_path, 12345, "full", "large-v3-turbo", None, music_filter_mode="off"
            )
            self.assertIsNone(miss_filter)

    def test_parse_hour_filter(self):
        self.assertEqual(parse_hour_filter("13-15,18"), {13, 14, 15, 18})
        self.assertIsNone(parse_hour_filter(None))


if __name__ == "__main__":
    unittest.main()
