#!/usr/bin/env python3
"""
Generate 1920x1080 broadcast graphics for all Hofstra Pride varsity sports
carrying the official Hofstra Pride and WRHU logos.

Uses headless Microsoft Edge (or Chrome) to render crisp HTML/SVG slides
at exact 1920x1080 resolution into root/assets/hofstra_sports/.
"""

import base64
import html
import os
import shutil
import struct
import subprocess
import tempfile
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
ASSETS_DIR = REPO_ROOT / "tools" / "assets"
OUTPUT_DIR = REPO_ROOT / "root" / "assets" / "hofstra_sports"

HOFSTRA_SVG_PATH = ASSETS_DIR / "HofstraPride.svg"
WRHU_PNG_PATH = ASSETS_DIR / "wrhu_wordmark.png"

SPORTS = [
    {
        "key": "wbball",
        "eyebrow": "WOMEN'S VARSITY ATHLETICS",
        "title_top": "WOMEN'S",
        "title_main": "BASKETBALL",
        "subtitle": "LIVE GAME COVERAGE",
        "filename": "hofstra_womens_basketball.png",
        "icon": "basketball",
    },
    {
        "key": "mbball",
        "eyebrow": "MEN'S VARSITY ATHLETICS",
        "title_top": "MEN'S",
        "title_main": "BASKETBALL",
        "subtitle": "LIVE GAME COVERAGE",
        "filename": "hofstra_mens_basketball.png",
        "icon": "basketball",
    },
    {
        "key": "baseball",
        "eyebrow": "MEN'S VARSITY ATHLETICS",
        "title_top": "HOFSTRA PRIDE",
        "title_main": "BASEBALL",
        "subtitle": "LIVE GAME COVERAGE",
        "filename": "hofstra_baseball.png",
        "icon": "baseball",
    },
    {
        "key": "softball",
        "eyebrow": "WOMEN'S VARSITY ATHLETICS",
        "title_top": "HOFSTRA PRIDE",
        "title_main": "SOFTBALL",
        "subtitle": "LIVE GAME COVERAGE",
        "filename": "hofstra_softball.png",
        "icon": "softball",
    },
    {
        "key": "mlax",
        "eyebrow": "MEN'S VARSITY ATHLETICS",
        "title_top": "MEN'S",
        "title_main": "LACROSSE",
        "subtitle": "LIVE GAME COVERAGE",
        "filename": "hofstra_mens_lacrosse.png",
        "icon": "lacrosse",
    },
    {
        "key": "wlax",
        "eyebrow": "WOMEN'S VARSITY ATHLETICS",
        "title_top": "WOMEN'S",
        "title_main": "LACROSSE",
        "subtitle": "LIVE GAME COVERAGE",
        "filename": "hofstra_womens_lacrosse.png",
        "icon": "lacrosse",
    },
    {
        "key": "msoc",
        "eyebrow": "MEN'S VARSITY ATHLETICS",
        "title_top": "MEN'S",
        "title_main": "SOCCER",
        "subtitle": "LIVE MATCH COVERAGE",
        "filename": "hofstra_mens_soccer.png",
        "icon": "soccer",
    },
    {
        "key": "wsoc",
        "eyebrow": "WOMEN'S VARSITY ATHLETICS",
        "title_top": "WOMEN'S",
        "title_main": "SOCCER",
        "subtitle": "LIVE MATCH COVERAGE",
        "filename": "hofstra_womens_soccer.png",
        "icon": "soccer",
    },
    {
        "key": "fhockey",
        "eyebrow": "WOMEN'S VARSITY ATHLETICS",
        "title_top": "HOFSTRA PRIDE",
        "title_main": "FIELD HOCKEY",
        "subtitle": "LIVE GAME COVERAGE",
        "filename": "hofstra_field_hockey.png",
        "icon": "field_hockey",
    },
    {
        "key": "vball",
        "eyebrow": "WOMEN'S VARSITY ATHLETICS",
        "title_top": "HOFSTRA PRIDE",
        "title_main": "VOLLEYBALL",
        "subtitle": "LIVE MATCH COVERAGE",
        "filename": "hofstra_volleyball.png",
        "icon": "volleyball",
    },
    {
        "key": "wrestling",
        "eyebrow": "MEN'S VARSITY ATHLETICS",
        "title_top": "HOFSTRA PRIDE",
        "title_main": "WRESTLING",
        "subtitle": "LIVE MATCH COVERAGE",
        "filename": "hofstra_wrestling.png",
        "icon": "wrestling",
    },
    {
        "key": "mcross",
        "eyebrow": "MEN'S VARSITY ATHLETICS",
        "title_top": "MEN'S CROSS",
        "title_main": "COUNTRY & TRACK",
        "subtitle": "LIVE MEET COVERAGE",
        "filename": "hofstra_mens_xc_track.png",
        "icon": "track",
    },
    {
        "key": "wcross",
        "eyebrow": "WOMEN'S VARSITY ATHLETICS",
        "title_top": "WOMEN'S CROSS",
        "title_main": "COUNTRY & TRACK",
        "subtitle": "LIVE MEET COVERAGE",
        "filename": "hofstra_womens_xc_track.png",
        "icon": "track",
    },
    {
        "key": "mgolf",
        "eyebrow": "MEN'S VARSITY ATHLETICS",
        "title_top": "MEN'S",
        "title_main": "GOLF",
        "subtitle": "TOURNAMENT COVERAGE",
        "filename": "hofstra_mens_golf.png",
        "icon": "golf",
    },
    {
        "key": "wgolf",
        "eyebrow": "WOMEN'S VARSITY ATHLETICS",
        "title_top": "WOMEN'S",
        "title_main": "GOLF",
        "subtitle": "TOURNAMENT COVERAGE",
        "filename": "hofstra_womens_golf.png",
        "icon": "golf",
    },
    {
        "key": "mten",
        "eyebrow": "MEN'S VARSITY ATHLETICS",
        "title_top": "MEN'S",
        "title_main": "TENNIS",
        "subtitle": "LIVE MATCH COVERAGE",
        "filename": "hofstra_mens_tennis.png",
        "icon": "tennis",
    },
    {
        "key": "wten",
        "eyebrow": "WOMEN'S VARSITY ATHLETICS",
        "title_top": "WOMEN'S",
        "title_main": "TENNIS",
        "subtitle": "LIVE MATCH COVERAGE",
        "filename": "hofstra_womens_tennis.png",
        "icon": "tennis",
    },
    {
        "key": "msd",
        "eyebrow": "MEN'S VARSITY ATHLETICS",
        "title_top": "MEN'S SWIMMING",
        "title_main": "& DIVING",
        "subtitle": "LIVE MEET COVERAGE",
        "filename": "hofstra_mens_swimming_diving.png",
        "icon": "swimming",
    },
    {
        "key": "wsd",
        "eyebrow": "WOMEN'S VARSITY ATHLETICS",
        "title_top": "WOMEN'S SWIMMING",
        "title_main": "& DIVING",
        "subtitle": "LIVE MEET COVERAGE",
        "filename": "hofstra_womens_swimming_diving.png",
        "icon": "swimming",
    },
    {
        "key": "general",
        "eyebrow": "HOFSTRA UNIVERSITY",
        "title_top": "HOFSTRA PRIDE",
        "title_main": "ATHLETICS",
        "subtitle": "LIVE SPORTS COVERAGE",
        "filename": "hofstra_athletics.png",
        "icon": "athletics",
    },
]


def sport_svg_icon(icon_type: str) -> str:
    gold = "#FFC72C"
    white = "#FFFFFF"
    navy = "#002A75"

    if icon_type == "basketball":
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <circle cx="160" cy="160" r="126" fill="{navy}" fill-opacity="0.72" stroke="{gold}" stroke-width="10"/>
          <path d="M34 160 H286" stroke="{gold}" stroke-width="8" fill="none"/>
          <path d="M160 34 V286" stroke="{gold}" stroke-width="8" fill="none"/>
          <path d="M68 72 C122 122, 122 198, 68 248" stroke="{gold}" stroke-width="8" fill="none"/>
          <path d="M252 72 C198 122, 198 198, 252 248" stroke="{gold}" stroke-width="8" fill="none"/>
          <circle cx="160" cy="160" r="142" fill="none" stroke="{white}" stroke-opacity="0.22" stroke-width="3" stroke-dasharray="10 10"/>
        </svg>"""

    if icon_type in ("baseball", "softball"):
        seam_color = gold if icon_type == "softball" else white
        ring_color = white if icon_type == "softball" else gold
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <circle cx="160" cy="160" r="124" fill="{navy}" fill-opacity="0.75" stroke="{ring_color}" stroke-width="10"/>
          <path d="M92 56 C134 116, 134 204, 92 264" stroke="{seam_color}" stroke-width="7" fill="none" stroke-linecap="round"/>
          <path d="M228 56 C186 116, 186 204, 228 264" stroke="{seam_color}" stroke-width="7" fill="none" stroke-linecap="round"/>
          <g stroke="{seam_color}" stroke-width="5" stroke-linecap="round">
            <line x1="98" y1="88" x2="118" y2="82"/><line x1="108" y1="118" x2="128" y2="114"/>
            <line x1="114" y1="148" x2="134" y2="148"/><line x1="112" y1="178" x2="132" y2="180"/>
            <line x1="106" y1="208" x2="126" y2="214"/><line x1="96" y1="236" x2="116" y2="244"/>
            <line x1="222" y1="88" x2="202" y2="82"/><line x1="212" y1="118" x2="192" y2="114"/>
            <line x1="206" y1="148" x2="186" y2="148"/><line x1="208" y1="178" x2="188" y2="180"/>
            <line x1="214" y1="208" x2="194" y2="214"/><line x1="224" y1="236" x2="204" y2="244"/>
          </g>
        </svg>"""

    if icon_type == "lacrosse":
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <circle cx="160" cy="160" r="138" fill="{navy}" fill-opacity="0.55" stroke="{gold}" stroke-opacity="0.4" stroke-width="4"/>
          <g transform="rotate(-38 160 160)">
            <line x1="160" y1="286" x2="160" y2="108" stroke="{white}" stroke-width="11" stroke-linecap="round"/>
            <path d="M160 108 L130 56 C126 34, 194 34, 190 56 L160 108 Z" fill="{navy}" stroke="{gold}" stroke-width="8" stroke-linejoin="round"/>
            <line x1="142" y1="62" x2="178" y2="62" stroke="{gold}" stroke-width="3"/>
            <line x1="148" y1="80" x2="172" y2="80" stroke="{gold}" stroke-width="3"/>
          </g>
          <g transform="rotate(38 160 160)">
            <line x1="160" y1="286" x2="160" y2="108" stroke="{white}" stroke-width="11" stroke-linecap="round"/>
            <path d="M160 108 L130 56 C126 34, 194 34, 190 56 L160 108 Z" fill="{navy}" stroke="{gold}" stroke-width="8" stroke-linejoin="round"/>
            <line x1="142" y1="62" x2="178" y2="62" stroke="{gold}" stroke-width="3"/>
            <line x1="148" y1="80" x2="172" y2="80" stroke="{gold}" stroke-width="3"/>
          </g>
          <circle cx="160" cy="212" r="22" fill="{gold}" stroke="{white}" stroke-width="4"/>
        </svg>"""

    if icon_type == "soccer":
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <circle cx="160" cy="160" r="126" fill="{navy}" fill-opacity="0.78" stroke="{gold}" stroke-width="10"/>
          <polygon points="160,114 204,146 187,198 133,198 116,146" fill="{gold}"/>
          <g stroke="{white}" stroke-width="7" stroke-linecap="round" fill="none">
            <line x1="160" y1="114" x2="160" y2="54"/>
            <line x1="204" y1="146" x2="258" y2="124"/>
            <line x1="187" y1="198" x2="226" y2="250"/>
            <line x1="133" y1="198" x2="94" y2="250"/>
            <line x1="116" y1="146" x2="62" y2="124"/>
          </g>
          <polygon points="160,34 190,56 160,64 130,56" fill="{white}" fill-opacity="0.9"/>
          <polygon points="278,120 268,158 248,142 256,112" fill="{white}" fill-opacity="0.9"/>
          <polygon points="42,120 52,158 72,142 64,112" fill="{white}" fill-opacity="0.9"/>
          <polygon points="236,256 198,274 202,248 228,236" fill="{white}" fill-opacity="0.9"/>
          <polygon points="84,256 122,274 118,248 92,236" fill="{white}" fill-opacity="0.9"/>
        </svg>"""

    if icon_type == "field_hockey":
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <circle cx="160" cy="160" r="138" fill="{navy}" fill-opacity="0.55" stroke="{gold}" stroke-opacity="0.4" stroke-width="4"/>
          <path d="M84 54 L182 238 C194 260, 224 262, 238 242 C248 228, 240 206, 224 204" fill="none" stroke="{white}" stroke-width="18" stroke-linecap="round"/>
          <path d="M84 54 L112 106" fill="none" stroke="{gold}" stroke-width="18" stroke-linecap="round"/>
          <path d="M226 54 L128 238 C116 260, 86 262, 72 242 C62 228, 70 206, 86 204" fill="none" stroke="{gold}" stroke-width="14" stroke-linecap="round"/>
          <circle cx="155" cy="196" r="24" fill="{white}" stroke="{gold}" stroke-width="6"/>
        </svg>"""

    if icon_type == "volleyball":
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <circle cx="160" cy="160" r="126" fill="{navy}" fill-opacity="0.78" stroke="{gold}" stroke-width="10"/>
          <path d="M160 160 C160 105, 198 62, 244 66" stroke="{white}" stroke-width="8" fill="none"/>
          <path d="M160 160 C208 188, 226 242, 196 280" stroke="{white}" stroke-width="8" fill="none"/>
          <path d="M160 160 C112 188, 70 165, 52 118" stroke="{white}" stroke-width="8" fill="none"/>
          <path d="M98 52 C142 74, 170 112, 160 160" stroke="{gold}" stroke-width="7" fill="none"/>
          <path d="M276 144 C236 170, 196 176, 160 160" stroke="{gold}" stroke-width="7" fill="none"/>
          <path d="M104 272 C126 228, 142 192, 160 160" stroke="{gold}" stroke-width="7" fill="none"/>
        </svg>"""

    if icon_type == "wrestling":
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <rect x="40" y="40" width="240" height="240" rx="28" fill="{navy}" fill-opacity="0.75" stroke="{gold}" stroke-width="9"/>
          <circle cx="160" cy="160" r="96" fill="none" stroke="{white}" stroke-width="7"/>
          <circle cx="160" cy="160" r="36" fill="{gold}" fill-opacity="0.22" stroke="{gold}" stroke-width="7"/>
          <line x1="126" y1="142" x2="126" y2="178" stroke="{white}" stroke-width="8" stroke-linecap="round"/>
          <line x1="194" y1="142" x2="194" y2="178" stroke="{gold}" stroke-width="8" stroke-linecap="round"/>
          <path d="M62 62 L92 92 M258 62 L228 92 M62 258 L92 228 M258 258 L228 228" stroke="{gold}" stroke-opacity="0.65" stroke-width="5" stroke-linecap="round"/>
        </svg>"""

    if icon_type == "track":
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <circle cx="160" cy="160" r="134" fill="{navy}" fill-opacity="0.65" stroke="{gold}" stroke-width="8"/>
          <path d="M58 214 H240 C268 214, 274 176, 246 168 L138 140 L108 168 L62 178 Z" fill="{white}"/>
          <path d="M64 214 H244" stroke="{gold}" stroke-width="10" stroke-linecap="round"/>
          <path d="M98 134 C140 90, 200 72, 266 64 C244 96, 214 114, 174 124" fill="none" stroke="{gold}" stroke-width="10" stroke-linecap="round"/>
          <path d="M84 152 C120 120, 168 104, 224 98" fill="none" stroke="{gold}" stroke-width="7" stroke-linecap="round"/>
          <path d="M54 244 H266" stroke="{white}" stroke-opacity="0.45" stroke-width="5" stroke-dasharray="18 12"/>
        </svg>"""

    if icon_type == "golf":
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <circle cx="160" cy="160" r="134" fill="{navy}" fill-opacity="0.65" stroke="{gold}" stroke-width="8"/>
          <ellipse cx="160" cy="236" rx="92" ry="26" fill="{gold}" fill-opacity="0.25" stroke="{white}" stroke-width="6"/>
          <ellipse cx="176" cy="236" rx="14" ry="6" fill="#050D1E"/>
          <line x1="176" y1="236" x2="176" y2="62" stroke="{white}" stroke-width="9" stroke-linecap="round"/>
          <polygon points="176,64 264,96 176,132" fill="{gold}"/>
          <circle cx="110" cy="222" r="18" fill="{white}" stroke="{gold}" stroke-width="4"/>
        </svg>"""

    if icon_type == "tennis":
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <circle cx="160" cy="160" r="136" fill="{navy}" fill-opacity="0.62" stroke="{gold}" stroke-width="6"/>
          <g transform="rotate(-35 160 160)">
            <ellipse cx="160" cy="106" rx="52" ry="68" fill="none" stroke="{white}" stroke-width="10"/>
            <line x1="160" y1="174" x2="160" y2="274" stroke="{gold}" stroke-width="14" stroke-linecap="round"/>
            <line x1="130" y1="70" x2="130" y2="142" stroke="{white}" stroke-opacity="0.55" stroke-width="3"/>
            <line x1="160" y1="42" x2="160" y2="170" stroke="{white}" stroke-opacity="0.55" stroke-width="3"/>
            <line x1="190" y1="70" x2="190" y2="142" stroke="{white}" stroke-opacity="0.55" stroke-width="3"/>
            <line x1="112" y1="106" x2="208" y2="106" stroke="{white}" stroke-opacity="0.55" stroke-width="3"/>
          </g>
          <g transform="rotate(35 160 160)">
            <ellipse cx="160" cy="106" rx="52" ry="68" fill="none" stroke="{gold}" stroke-width="10"/>
            <line x1="160" y1="174" x2="160" y2="274" stroke="{white}" stroke-width="14" stroke-linecap="round"/>
          </g>
          <circle cx="160" cy="218" r="24" fill="{gold}" stroke="{white}" stroke-width="5"/>
          <path d="M142 204 C154 214, 154 224, 142 232" stroke="{white}" stroke-width="4" fill="none"/>
          <path d="M178 204 C166 214, 166 224, 178 232" stroke="{white}" stroke-width="4" fill="none"/>
        </svg>"""

    if icon_type == "swimming":
        return f"""
        <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
          <circle cx="160" cy="160" r="134" fill="{navy}" fill-opacity="0.68" stroke="{gold}" stroke-width="8"/>
          <circle cx="212" cy="108" r="20" fill="{gold}"/>
          <path d="M98 148 L156 114 L200 144" fill="none" stroke="{white}" stroke-width="14" stroke-linecap="round" stroke-linejoin="round"/>
          <path d="M52 186 Q88 164 124 186 T196 186 T268 186" fill="none" stroke="{gold}" stroke-width="10" stroke-linecap="round"/>
          <path d="M52 224 Q88 202 124 224 T196 224 T268 224" fill="none" stroke="{white}" stroke-width="9" stroke-linecap="round"/>
        </svg>"""

    # Default athletics shield
    return f"""
    <svg viewBox="0 0 320 320" width="380" height="380" xmlns="http://www.w3.org/2000/svg">
      <path d="M160 32 L268 72 V154 C268 224, 218 268, 160 292 C102 268, 52 224, 52 154 V72 Z"
            fill="{navy}" fill-opacity="0.82" stroke="{gold}" stroke-width="11" stroke-linejoin="round"/>
      <path d="M160 60 L242 90 V152 C242 206, 204 242, 160 262 C116 242, 78 206, 78 152 V90 Z"
            fill="none" stroke="{white}" stroke-opacity="0.45" stroke-width="4"/>
      <polygon points="160,96 176,136 218,136 184,162 196,204 160,178 124,204 136,162 102,136 144,136"
               fill="{gold}"/>
    </svg>"""


def build_html(sport: dict, hofstra_svg_b64: str, wrhu_png_b64: str) -> str:
    eyebrow = html.escape(sport["eyebrow"])
    title_top = html.escape(sport["title_top"])
    title_main = html.escape(sport["title_main"])
    subtitle = html.escape(sport["subtitle"])
    icon_svg = sport_svg_icon(sport["icon"])

    # Adjust main font size slightly for long multi-word titles so nothing wraps awkwardly
    main_size = "108px"
    if len(sport["title_main"]) >= 14:
        main_size = "88px"
    elif len(sport["title_main"]) >= 11:
        main_size = "96px"

    waveform_bars = []
    heights = [26, 48, 80, 56, 98, 128, 76, 112, 64, 90, 138, 86, 52, 108, 72, 44, 88, 118, 66, 40, 74, 50, 30]
    for i, h in enumerate(heights):
        x = i * 18
        y = (150 - h) // 2
        waveform_bars.append(
            f'<rect x="{x}" y="{y}" width="8" height="{h}" rx="4" fill="#FFC72C" fill-opacity="0.32"/>'
        )
    waveform_svg = "".join(waveform_bars)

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
    background: #00153D;
    color: #FFFFFF;
  }}
  .canvas {{
    position: relative;
    width: 1920px;
    height: 1080px;
    background:
      radial-gradient(circle at 76% 48%, rgba(0, 82, 204, 0.52) 0%, rgba(0, 32, 96, 0.0) 58%),
      radial-gradient(circle at 18% 82%, rgba(255, 199, 44, 0.14) 0%, transparent 45%),
      linear-gradient(125deg, #001030 0%, #002366 48%, #003594 100%);
  }}
  /* Diagonal broadcast slashes */
  .slash-gold {{
    position: absolute;
    top: -120px;
    right: 360px;
    width: 34px;
    height: 1360px;
    background: linear-gradient(180deg, #FFC72C 0%, #FFD95E 50%, #E5A900 100%);
    transform: skewX(-18deg);
    opacity: 0.92;
  }}
  .slash-gold-thin {{
    position: absolute;
    top: -120px;
    right: 416px;
    width: 10px;
    height: 1360px;
    background: #FFC72C;
    transform: skewX(-18deg);
    opacity: 0.45;
  }}
  .slash-navy {{
    position: absolute;
    top: 0;
    right: 0;
    width: 560px;
    height: 1080px;
    background: linear-gradient(160deg, rgba(0, 16, 48, 0.72) 0%, rgba(0, 10, 32, 0.92) 100%);
    clip-path: polygon(28% 0, 100% 0, 100% 100%, 0% 100%);
  }}
  .grid-overlay {{
    position: absolute;
    inset: 0;
    background-image:
      linear-gradient(rgba(255, 255, 255, 0.03) 1px, transparent 1px),
      linear-gradient(90deg, rgba(255, 255, 255, 0.03) 1px, transparent 1px);
    background-size: 64px 64px;
    pointer-events: none;
  }}
  .top-accent {{
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 10px;
    background: linear-gradient(90deg, #FFC72C 0%, #FFD859 60%, #003594 100%);
  }}
  .header {{
    position: relative;
    z-index: 5;
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    padding: 58px 82px 0 82px;
  }}
  .hofstra-badge {{
    display: inline-flex;
    align-items: center;
    gap: 24px;
    background: rgba(255, 255, 255, 0.97);
    border: 4px solid #FFC72C;
    border-radius: 22px;
    padding: 18px 34px;
    box-shadow: 0 18px 44px rgba(0, 0, 0, 0.45);
  }}
  .hofstra-badge img {{
    height: 118px;
    width: auto;
    display: block;
  }}
  .wrhu-lockup {{
    display: flex;
    flex-direction: column;
    align-items: center;
    background: rgba(0, 18, 56, 0.88);
    border: 3px solid rgba(255, 199, 44, 0.85);
    border-radius: 22px;
    padding: 18px 34px 16px 34px;
    box-shadow: 0 18px 44px rgba(0, 0, 0, 0.5);
    backdrop-filter: blur(6px);
  }}
  .wrhu-wordmark {{
    height: 76px;
    width: auto;
    display: block;
    margin-bottom: 10px;
  }}
  .wrhu-bar {{
    background: #003594;
    border: 1.5px solid rgba(255, 199, 44, 0.7);
    border-radius: 6px;
    padding: 6px 20px;
    font-size: 18px;
    font-weight: 800;
    letter-spacing: 2.2px;
    color: #FFFFFF;
    text-transform: uppercase;
    margin-bottom: 8px;
  }}
  .wrhu-bar span {{
    color: #FFC72C;
    margin: 0 8px;
  }}
  .wrhu-freq {{
    font-size: 20px;
    font-weight: 800;
    letter-spacing: 2.5px;
    color: #FFC72C;
    text-transform: uppercase;
  }}
  .main-stage {{
    position: relative;
    z-index: 5;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 62px 96px 0 88px;
    height: 670px;
  }}
  .left-col {{
    max-width: 1110px;
  }}
  .live-pill {{
    display: inline-flex;
    align-items: center;
    gap: 14px;
    background: #FFC72C;
    color: #00153D;
    font-size: 26px;
    font-weight: 900;
    letter-spacing: 3px;
    text-transform: uppercase;
    padding: 11px 28px;
    border-radius: 999px;
    box-shadow: 0 10px 26px rgba(255, 199, 44, 0.35);
    margin-bottom: 28px;
  }}
  .live-dot {{
    width: 16px;
    height: 16px;
    border-radius: 50%;
    background: #C8102E;
    box-shadow: 0 0 0 4px rgba(200, 16, 46, 0.25);
  }}
  .eyebrow {{
    font-size: 30px;
    font-weight: 700;
    letter-spacing: 5px;
    color: #BFD6FF;
    text-transform: uppercase;
    margin-bottom: 14px;
  }}
  .title-top {{
    font-size: 64px;
    font-weight: 800;
    line-height: 1.04;
    letter-spacing: 3px;
    color: #FFC72C;
    text-transform: uppercase;
    text-shadow: 0 6px 20px rgba(0, 0, 0, 0.45);
  }}
  .title-main {{
    font-size: {main_size};
    font-weight: 900;
    line-height: 0.98;
    letter-spacing: 2px;
    color: #FFFFFF;
    text-transform: uppercase;
    text-shadow: 0 10px 28px rgba(0, 0, 0, 0.55);
    margin-top: 6px;
  }}
  .divider-row {{
    display: flex;
    align-items: center;
    gap: 24px;
    margin-top: 34px;
  }}
  .divider-bar {{
    width: 160px;
    height: 8px;
    border-radius: 4px;
    background: #FFC72C;
  }}
  .subtitle {{
    font-size: 30px;
    font-weight: 700;
    letter-spacing: 4px;
    color: #E7F0FF;
    text-transform: uppercase;
  }}
  .right-col {{
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 470px;
    height: 470px;
    margin-right: 16px;
  }}
  .emblem-glow {{
    position: absolute;
    width: 440px;
    height: 440px;
    border-radius: 50%;
    background: radial-gradient(circle, rgba(255, 199, 44, 0.22) 0%, rgba(0, 53, 148, 0.08) 65%, transparent 75%);
  }}
  .waveform-wrap {{
    position: absolute;
    left: 88px;
    bottom: 112px;
    z-index: 4;
    opacity: 0.9;
  }}
  .footer {{
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 92px;
    z-index: 6;
    background: rgba(0, 11, 34, 0.94);
    border-top: 4px solid #FFC72C;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 82px;
  }}
  .footer-left {{
    font-size: 26px;
    font-weight: 800;
    letter-spacing: 3px;
    color: #FFFFFF;
    text-transform: uppercase;
  }}
  .footer-left span {{
    color: #FFC72C;
  }}
  .footer-right {{
    display: flex;
    align-items: center;
    gap: 20px;
    font-size: 24px;
    font-weight: 800;
    letter-spacing: 2.2px;
    color: #FFC72C;
    text-transform: uppercase;
  }}
  .channel-tag {{
    background: #003594;
    border: 2px solid #FFC72C;
    color: #FFFFFF;
    padding: 8px 20px;
    border-radius: 8px;
    font-size: 22px;
  }}
</style>
</head>
<body>
  <div class="canvas">
    <div class="grid-overlay"></div>
    <div class="slash-navy"></div>
    <div class="slash-gold-thin"></div>
    <div class="slash-gold"></div>
    <div class="top-accent"></div>

    <div class="header">
      <div class="hofstra-badge">
        <img src="data:image/svg+xml;base64,{hofstra_svg_b64}" alt="Hofstra Pride Logo"/>
      </div>

      <div class="wrhu-lockup">
        <img class="wrhu-wordmark" src="data:image/png;base64,{wrhu_png_b64}" alt="WRHU Logo"/>
        <div class="wrhu-bar">RADIO <span>&#9670;</span> HOFSTRA UNIVERSITY</div>
        <div class="wrhu-freq">88.7 FM &bull; HAWC &bull; WRHU.ORG</div>
      </div>
    </div>

    <div class="main-stage">
      <div class="left-col">
        <div class="live-pill"><span class="live-dot"></span>{subtitle}</div>
        <div class="eyebrow">{eyebrow}</div>
        <div class="title-top">{title_top}</div>
        <div class="title-main">{title_main}</div>
        <div class="divider-row">
          <div class="divider-bar"></div>
          <div class="subtitle">WRHU SPORTS NETWORK</div>
        </div>
      </div>

      <div class="right-col">
        <div class="emblem-glow"></div>
        {icon_svg}
      </div>
    </div>

    <div class="waveform-wrap">
      <svg viewBox="0 0 420 150" width="420" height="150" xmlns="http://www.w3.org/2000/svg">
        {waveform_svg}
      </svg>
    </div>

    <div class="footer">
      <div class="footer-left">HOFSTRA PRIDE ATHLETICS <span>&bull;</span> LIVE RADIO BROADCAST</div>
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
    raise RuntimeError("No headless Chromium/Edge browser found to render PNGs.")


def png_dimensions(path: Path) -> tuple[int, int]:
    with open(path, "rb") as f:
        header = f.read(24)
    if header[:8] != b"\x89PNG\r\n\x1a\n":
        raise ValueError(f"Invalid PNG header: {path}")
    width, height = struct.unpack(">II", header[16:24])
    return width, height


def main() -> None:
    if not HOFSTRA_SVG_PATH.exists():
        raise FileNotFoundError(f"Missing Hofstra logo SVG: {HOFSTRA_SVG_PATH}")
    if not WRHU_PNG_PATH.exists():
        raise FileNotFoundError(f"Missing WRHU wordmark PNG: {WRHU_PNG_PATH}")

    browser = find_browser()
    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)

    hofstra_svg_b64 = base64.b64encode(HOFSTRA_SVG_PATH.read_bytes()).decode("ascii")
    wrhu_png_b64 = base64.b64encode(WRHU_PNG_PATH.read_bytes()).decode("ascii")

    with tempfile.TemporaryDirectory(prefix="hofstra_gfx_") as tmpdir:
        tmp_path = Path(tmpdir)
        profile_dir = tmp_path / "edge_profile"
        profile_dir.mkdir(parents=True, exist_ok=True)

        for idx, sport in enumerate(SPORTS, start=1):
            html_file = tmp_path / f"{sport['key']}.html"
            out_file = OUTPUT_DIR / sport["filename"]
            html_file.write_text(build_html(sport, hofstra_svg_b64, wrhu_png_b64), encoding="utf-8")

            cmd = [
                browser,
                "--headless=new",
                "--disable-gpu",
                "--no-sandbox",
                "--hide-scrollbars",
                "--force-device-scale-factor=1",
                f"--user-data-dir={profile_dir}",
                "--window-size=1920,1080",
                f"--screenshot={out_file}",
                html_file.as_uri(),
            ]
            result = subprocess.run(cmd, capture_output=True, text=True, timeout=45)
            if result.returncode != 0 or not out_file.exists():
                raise RuntimeError(
                    f"Failed rendering {sport['filename']} (exit {result.returncode}): {result.stderr}"
                )

            w, h = png_dimensions(out_file)
            if (w, h) != (1920, 1080):
                raise RuntimeError(f"Unexpected dimensions for {out_file}: {w}x{h} (expected 1920x1080)")

            print(f"[{idx:02d}/{len(SPORTS):02d}] Generated {out_file.name} ({w}x{h}, {out_file.stat().st_size} bytes)")


if __name__ == "__main__":
    main()
