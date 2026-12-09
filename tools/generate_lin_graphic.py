#!/usr/bin/env python3
"""
Generate the 1920x1080 broadcast graphic for Long Island Nets home games
featuring an original close-up basketball action background, the official
Long Island Nets logo, and the "Powered by WRHU Radio Hofstra University"
broadcast lockup.

Uses headless Microsoft Edge (or Chrome) to render an exact 1920x1080 PNG
into root/assets/long_island_nets/long_island_nets_wrhu.png.
"""

import base64
import os
import shutil
import struct
import subprocess
import tempfile
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
ASSETS_DIR = REPO_ROOT / "tools" / "assets"
OUTPUT_DIR = REPO_ROOT / "root" / "assets" / "long_island_nets"
OUTPUT_FILE = OUTPUT_DIR / "long_island_nets_wrhu.png"

LIN_SVG_PATH = ASSETS_DIR / "LongIslandNets.svg"
WRHU_PNG_PATH = ASSETS_DIR / "wrhu_wordmark.png"
ACTION_BG_PATH = ASSETS_DIR / "lin_action_bg.png"


def build_html(lin_svg_b64: str, wrhu_png_b64: str, bg_png_b64: str) -> str:
    return f"""<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
  * {{ box-sizing: border-box; margin: 0; padding: 0; }}
  html, body {{
    width: 1920px;
    height: 1080px;
    overflow: hidden;
    font-family: "Segoe UI", "Montserrat", "Arial Black", Arial, sans-serif;
    background: #07090E;
    color: #FFFFFF;
  }}
  .canvas {{
    position: relative;
    width: 1920px;
    height: 1080px;
    background: #07090E;
  }}
  .bg-photo {{
    position: absolute;
    inset: 0;
    width: 1920px;
    height: 1080px;
    object-fit: cover;
    object-position: center center;
    filter: contrast(1.06) saturate(1.08);
  }}
  /* Left and bottom broadcast scrim so action on the right stays vivid */
  .scrim-left {{
    position: absolute;
    inset: 0;
    background:
      linear-gradient(90deg,
        rgba(6, 9, 16, 0.94) 0%,
        rgba(6, 9, 16, 0.84) 36%,
        rgba(6, 9, 16, 0.42) 56%,
        rgba(6, 9, 16, 0.08) 76%,
        rgba(6, 9, 16, 0.02) 100%),
      linear-gradient(180deg,
        rgba(6, 9, 16, 0.35) 0%,
        rgba(6, 9, 16, 0.0) 24%,
        rgba(6, 9, 16, 0.0) 72%,
        rgba(6, 9, 16, 0.86) 100%);
  }}
  /* Subtle broadcast diagonal accent streaks */
  .slash-accent-1 {{
    position: absolute;
    top: -120px;
    left: 820px;
    width: 6px;
    height: 1360px;
    background: linear-gradient(180deg, rgba(255, 199, 44, 0.0) 0%, rgba(255, 199, 44, 0.45) 50%, rgba(255, 199, 44, 0.0) 100%);
    transform: skewX(-18deg);
  }}
  .slash-accent-2 {{
    position: absolute;
    top: -120px;
    left: 842px;
    width: 2px;
    height: 1360px;
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.0) 0%, rgba(220, 228, 240, 0.32) 50%, rgba(255, 255, 255, 0.0) 100%);
    transform: skewX(-18deg);
  }}
  .top-accent {{
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 9px;
    z-index: 8;
    background: linear-gradient(90deg, #0038A1 0%, #DE003C 32%, #FFFFFF 54%, #FFC72C 82%, #003594 100%);
  }}
  .content {{
    position: relative;
    z-index: 5;
    width: 100%;
    height: 988px;
    padding: 58px 82px 42px 72px;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
  }}
  .hero-top {{
    display: flex;
    align-items: center;
    gap: 28px;
    max-width: 855px;
  }}
  .lin-logo-card {{
    display: flex;
    align-items: center;
    justify-content: center;
    width: 224px;
    height: 224px;
    border-radius: 26px;
    background: radial-gradient(circle at 50% 45%, rgba(28, 34, 48, 0.92) 0%, rgba(10, 13, 20, 0.96) 100%);
    border: 3px solid rgba(255, 255, 255, 0.28);
    box-shadow:
      0 22px 52px rgba(0, 0, 0, 0.72),
      inset 0 0 28px rgba(255, 255, 255, 0.06);
    padding: 14px;
    flex-shrink: 0;
  }}
  .lin-logo-card img {{
    width: 100%;
    height: 100%;
    object-fit: contain;
    display: block;
    filter: drop-shadow(0 8px 18px rgba(0, 0, 0, 0.55));
  }}
  .title-block {{
    max-width: 590px;
  }}
  .live-pill {{
    display: inline-flex;
    align-items: center;
    gap: 12px;
    background: linear-gradient(90deg, #FFC72C 0%, #FFD95E 100%);
    color: #091224;
    font-size: 20px;
    font-weight: 900;
    letter-spacing: 2.6px;
    text-transform: uppercase;
    padding: 9px 22px;
    border-radius: 999px;
    box-shadow: 0 10px 26px rgba(255, 199, 44, 0.30);
    margin-bottom: 16px;
  }}
  .live-dot {{
    width: 13px;
    height: 13px;
    border-radius: 50%;
    background: #DE003C;
    box-shadow: 0 0 0 4px rgba(222, 0, 60, 0.24);
  }}
  .eyebrow {{
    font-size: 23px;
    font-weight: 800;
    letter-spacing: 4.2px;
    color: #B8C7E0;
    text-transform: uppercase;
    margin-bottom: 6px;
  }}
  .title-team {{
    font-size: 54px;
    font-weight: 900;
    line-height: 1.02;
    letter-spacing: 1.5px;
    color: #FFFFFF;
    text-transform: uppercase;
    text-shadow: 0 10px 28px rgba(0, 0, 0, 0.72);
    white-space: nowrap;
  }}
  .title-sport {{
    font-size: 46px;
    font-weight: 800;
    line-height: 1.08;
    letter-spacing: 3.5px;
    color: #FFC72C;
    text-transform: uppercase;
    margin-top: 4px;
    text-shadow: 0 8px 22px rgba(0, 0, 0, 0.68);
  }}
  .venue-row {{
    display: flex;
    align-items: center;
    gap: 16px;
    margin-top: 18px;
  }}
  .venue-bar {{
    width: 64px;
    height: 6px;
    border-radius: 3px;
    background: linear-gradient(90deg, #0038A1 0%, #DE003C 50%, #FFC72C 100%);
  }}
  .venue-text {{
    font-size: 21px;
    font-weight: 700;
    letter-spacing: 2.5px;
    color: #E2EAF6;
    text-transform: uppercase;
    text-shadow: 0 4px 14px rgba(0, 0, 0, 0.75);
    white-space: nowrap;
  }}

  .lower-left {{
    display: flex;
    align-items: flex-end;
    justify-content: flex-start;
  }}
  .powered-card {{
    display: inline-flex;
    align-items: center;
    gap: 30px;
    background: rgba(8, 16, 38, 0.90);
    border: 3px solid rgba(255, 199, 44, 0.88);
    border-radius: 24px;
    padding: 22px 38px;
    box-shadow: 0 20px 50px rgba(0, 0, 0, 0.65);
    backdrop-filter: blur(8px);
  }}
  .powered-left {{
    display: flex;
    flex-direction: column;
    align-items: flex-start;
  }}
  .powered-label {{
    font-size: 18px;
    font-weight: 900;
    letter-spacing: 4.5px;
    color: #FFC72C;
    text-transform: uppercase;
    margin-bottom: 8px;
  }}
  .wrhu-wordmark {{
    height: 82px;
    width: auto;
    display: block;
    filter: drop-shadow(0 4px 12px rgba(0, 0, 0, 0.45));
  }}
  .powered-divider {{
    width: 3px;
    height: 108px;
    background: linear-gradient(180deg, rgba(255, 199, 44, 0.15) 0%, #FFC72C 50%, rgba(255, 199, 44, 0.15) 100%);
    border-radius: 2px;
  }}
  .powered-right {{
    display: flex;
    flex-direction: column;
    gap: 10px;
  }}
  .wrhu-bar {{
    background: #003594;
    border: 2px solid rgba(255, 199, 44, 0.85);
    border-radius: 8px;
    padding: 8px 22px;
    font-size: 22px;
    font-weight: 900;
    letter-spacing: 2.4px;
    color: #FFFFFF;
    text-transform: uppercase;
  }}
  .wrhu-bar span {{
    color: #FFC72C;
    margin: 0 8px;
  }}
  .wrhu-sub {{
    font-size: 20px;
    font-weight: 800;
    letter-spacing: 2.5px;
    color: #FFC72C;
    text-transform: uppercase;
  }}

  .footer {{
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 92px;
    z-index: 7;
    background: rgba(5, 10, 24, 0.95);
    border-top: 4px solid #FFC72C;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 82px;
  }}
  .footer-left {{
    font-size: 25px;
    font-weight: 800;
    letter-spacing: 3px;
    color: #FFFFFF;
    text-transform: uppercase;
  }}
  .footer-left span {{
    color: #FFC72C;
    margin: 0 8px;
  }}
  .footer-right {{
    display: flex;
    align-items: center;
    gap: 18px;
  }}
  .channel-tag {{
    background: #003594;
    border: 2px solid #FFC72C;
    color: #FFFFFF;
    padding: 8px 20px;
    border-radius: 8px;
    font-size: 21px;
    font-weight: 800;
    letter-spacing: 2px;
    text-transform: uppercase;
  }}
</style>
</head>
<body>
  <div class="canvas">
    <img class="bg-photo" src="data:image/png;base64,{bg_png_b64}" alt="Basketball action shot"/>
    <div class="scrim-left"></div>
    <div class="slash-accent-1"></div>
    <div class="slash-accent-2"></div>
    <div class="top-accent"></div>

    <div class="content">
      <div class="hero-top">
        <div class="lin-logo-card">
          <img src="data:image/svg+xml;base64,{lin_svg_b64}" alt="Long Island Nets Logo"/>
        </div>

        <div class="title-block">
          <div class="live-pill"><span class="live-dot"></span>LIVE HOME GAME COVERAGE</div>
          <div class="eyebrow">NBA G LEAGUE ON WRHU</div>
          <div class="title-team">LONG ISLAND NETS</div>
          <div class="title-sport">HOME BASKETBALL</div>
          <div class="venue-row">
            <div class="venue-bar"></div>
            <div class="venue-text">NASSAU COLISEUM &bull; UNIONDALE, NY</div>
          </div>
        </div>
      </div>

      <div class="lower-left">
        <div class="powered-card">
          <div class="powered-left">
            <div class="powered-label">POWERED BY</div>
            <img class="wrhu-wordmark" src="data:image/png;base64,{wrhu_png_b64}" alt="WRHU Radio Hofstra University"/>
          </div>
          <div class="powered-divider"></div>
          <div class="powered-right">
            <div class="wrhu-bar">RADIO <span>&#9670;</span> HOFSTRA UNIVERSITY</div>
            <div class="wrhu-sub">WRHU 88.7 FM &bull; HAWC &bull; WRHU.ORG</div>
          </div>
        </div>
      </div>
    </div>

    <div class="footer">
      <div class="footer-left">LONG ISLAND NETS BASKETBALL <span>&bull;</span> LIVE WEBSTREAM BROADCAST</div>
      <div class="footer-right">
        <div class="channel-tag">WRHU 88.7 FM</div>
        <div class="channel-tag">HAWC STREAM</div>
      </div>
    </div>
  </div>
</body>
</html>
"""


def find_browser() -> str:
    candidates = [
        r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe",
        r"C:\Program Files\Microsoft\Edge\Application\msedge.exe",
        r"C:\Program Files\Google\Chrome\Application\chrome.exe",
        shutil.which("msedge") or "",
        shutil.which("google-chrome") or "",
        shutil.which("chromium") or "",
    ]
    for path in candidates:
        if path and os.path.exists(path):
            return path
    raise RuntimeError("No headless Chromium/Edge browser found to render PNG.")


def png_dimensions(path: Path) -> tuple[int, int]:
    with open(path, "rb") as f:
        header = f.read(24)
    if header[:8] != b"\x89PNG\r\n\x1a\n":
        raise ValueError(f"Invalid PNG header: {path}")
    width, height = struct.unpack(">II", header[16:24])
    return width, height


def main() -> None:
    for required in (LIN_SVG_PATH, WRHU_PNG_PATH, ACTION_BG_PATH):
        if not required.exists():
            raise FileNotFoundError(f"Missing required source asset: {required}")

    browser = find_browser()
    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)

    lin_svg_b64 = base64.b64encode(LIN_SVG_PATH.read_bytes()).decode("ascii")
    wrhu_png_b64 = base64.b64encode(WRHU_PNG_PATH.read_bytes()).decode("ascii")
    bg_png_b64 = base64.b64encode(ACTION_BG_PATH.read_bytes()).decode("ascii")

    with tempfile.TemporaryDirectory(prefix="lin_gfx_") as tmpdir:
        tmp_path = Path(tmpdir)
        profile_dir = tmp_path / "edge_profile"
        profile_dir.mkdir(parents=True, exist_ok=True)

        html_file = tmp_path / "long_island_nets.html"
        html_file.write_text(build_html(lin_svg_b64, wrhu_png_b64, bg_png_b64), encoding="utf-8")

        cmd = [
            browser,
            "--headless=new",
            "--disable-gpu",
            "--no-sandbox",
            "--hide-scrollbars",
            "--force-device-scale-factor=1",
            f"--user-data-dir={profile_dir}",
            "--window-size=1920,1080",
            f"--screenshot={OUTPUT_FILE}",
            html_file.as_uri(),
        ]
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=45)
        if result.returncode != 0 or not OUTPUT_FILE.exists():
            raise RuntimeError(
                f"Failed rendering {OUTPUT_FILE.name} (exit {result.returncode}): {result.stderr}"
            )

        w, h = png_dimensions(OUTPUT_FILE)
        if (w, h) != (1920, 1080):
            raise RuntimeError(f"Unexpected dimensions for {OUTPUT_FILE}: {w}x{h} (expected 1920x1080)")

        print(f"Generated {OUTPUT_FILE.relative_to(REPO_ROOT)} ({w}x{h}, {OUTPUT_FILE.stat().st_size} bytes)")


if __name__ == "__main__":
    main()
