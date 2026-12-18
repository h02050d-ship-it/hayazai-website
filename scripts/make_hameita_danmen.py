#!/usr/bin/env python3
"""桧羽目板（本実・目透し）の断面図を実寸どおりに描く。

元図: Drive「桧羽目板_目透し_断面図_12x113.png」（加工図のトレース）
  板の全幅 113（8 + 面101 + 4）、厚さ 12
  左 = 実（さね・凸）: 厚3.7、上の肩 x=8・下の肩 x=10
  右 = 溝（凹）: 幅4、上の肩から奥まで7・下の肩から奥まで11
  上面の角 C1 面取り
はめ合わせると 1枚あたりの送り（働き幅）= 103、見える面 101、目地 2。

出力: images/hameita/hameita_mesukashi_danmen.svg（→ Chromeで PNG 化）
"""
from pathlib import Path

OUT = Path(__file__).resolve().parent.parent / "images" / "hameita"
OUT.mkdir(parents=True, exist_ok=True)

FONT = "'Hiragino Sans','Hiragino Kaku Gothic ProN','Noto Sans JP','Yu Gothic',sans-serif"
INK = "#3b2f22"
DIM = "#555"
ACC = "#c0392b"     # 強調（目地・働き幅）
WOOD_A = "#f1dcb4"
WOOD_B = "#e7c993"
GRAIN = "#d9bb86"

# 1枚の輪郭（mm、x=左端、y=上面から下向き）
T_TOP, T_BOT = 4.15, 7.85      # 実の上下（厚3.7）
G_TOP, G_BOT = 4.0, 8.0        # 溝の上下（幅4）
PROFILE = [
    (9, 0), (108, 0), (109, 1), (109, G_TOP), (102, G_TOP), (102, G_BOT),
    (113, G_BOT), (113, 12), (10, 12), (10, T_BOT), (0, T_BOT), (0, T_TOP),
    (8, T_TOP), (8, 1),
]


def board(ox, oy, s, x0, fill, clip_id=None, clip=None):
    """ox,oy=画面上の原点、s=px/mm、x0=板の左端(mm, はめ合わせ上の位置)"""
    pts = " ".join(f"{ox + (x0 + x) * s:.2f},{oy + y * s:.2f}" for x, y in PROFILE)
    cp = f' clip-path="url(#{clip_id})"' if clip_id else ""
    grain = "".join(
        f'<line x1="{ox + (x0 + 11) * s:.1f}" y1="{oy + yy * s:.1f}" x2="{ox + (x0 + 101) * s:.1f}" '
        f'y2="{oy + yy * s:.1f}" stroke="{GRAIN}" stroke-width="{max(0.6, s * 0.08):.2f}"/>'
        for yy in (2.4, 9.8)
    )
    return f'<g{cp}><polygon points="{pts}" fill="{fill}" stroke="{INK}" stroke-width="{max(1.2, s * 0.12):.2f}" stroke-linejoin="round"/>{grain}</g>'


def hdim(x1, x2, y, ext_from, label, color=DIM, size=16, weight=500, above=True, ext2=None):
    """水平寸法。ext_from=寸法補助線の起点y（x1側）, ext2=x2側（省略時は同じ）"""
    ext2 = ext_from if ext2 is None else ext2
    ty = y - 7 if above else y + size + 4
    a = 7
    return (
        f'<line x1="{x1}" y1="{ext_from}" x2="{x1}" y2="{y + (-6 if above else 6)}" stroke="{color}" stroke-width="1"/>'
        f'<line x1="{x2}" y1="{ext2}" x2="{x2}" y2="{y + (-6 if above else 6)}" stroke="{color}" stroke-width="1"/>'
        f'<line x1="{x1}" y1="{y}" x2="{x2}" y2="{y}" stroke="{color}" stroke-width="1.4"/>'
        f'<path d="M{x1},{y} l{a},-3.5 v7 z M{x2},{y} l-{a},-3.5 v7 z" fill="{color}"/>'
        f'<text x="{(x1 + x2) / 2}" y="{ty}" text-anchor="middle" font-size="{size}" font-weight="{weight}" fill="{color}">{label}</text>'
    )


def vdim(x, y1, y2, label, color=DIM, size=16, left=True):
    a = 7
    tx = x - 10 if left else x + 10
    anchor = "end" if left else "start"
    return (
        f'<line x1="{x}" y1="{y1}" x2="{x}" y2="{y2}" stroke="{color}" stroke-width="1.4"/>'
        f'<path d="M{x},{y1} l-3.5,{a} h7 z M{x},{y2} l-3.5,-{a} h7 z" fill="{color}"/>'
        f'<text x="{tx}" y="{(y1 + y2) / 2 + size * 0.35}" text-anchor="{anchor}" font-size="{size}" fill="{color}">{label}</text>'
    )


W, H = 1200, 1430
svg = [f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {W} {H}" width="{W}" height="{H}" font-family="{FONT}">',
       f'<rect width="{W}" height="{H}" fill="#fff"/>']

# ---- タイトル
svg.append(f'<text x="60" y="66" font-size="34" font-weight="700" fill="{INK}">桧羽目板（本実・目透し）断面図</text>')
svg.append(f'<text x="60" y="104" font-size="19" fill="#666">厚さ12mm ／ 働き幅103mm ／ 目透し（目地）2mm　　単位：mm</text>')
svg.append(f'<line x1="60" y1="124" x2="{W - 60}" y2="124" stroke="#e2d6c2" stroke-width="2"/>')

# ---- ① はめ合わせた状態（3枚）
s1, oy1 = 4.6, 300
ox1 = 120 - (-60) * s1 * 0 + 40   # 画面左
# 表示範囲 mm: -40 .. 190
vx0, vx1 = -40, 190
ox1 = 80 - vx0 * s1
svg.append(f'<text x="60" y="168" font-size="22" font-weight="700" fill="{INK}">① 張ったところ（横から見た断面）</text>')
svg.append(f'<defs><clipPath id="c1"><rect x="{ox1 + vx0 * s1}" y="{oy1 - 20}" width="{(vx1 - vx0) * s1}" height="{12 * s1 + 40}"/></clipPath></defs>')
for x0, f in ((-103, WOOD_B), (0, WOOD_A), (103, WOOD_B)):
    svg.append(board(ox1, oy1, s1, x0, f, "c1"))
# 切断線（波線）
for vx in (vx0, vx1):
    X = ox1 + vx * s1
    svg.append(f'<path d="M{X},{oy1 - 14} q6,10 0,20 q-6,10 0,20 q6,10 0,20 q-6,10 0,20" fill="none" stroke="#999" stroke-width="1.2" stroke-dasharray="4 3"/>')
X = lambda mm: ox1 + mm * s1
# 働き幅 103（面の始まり→次の板の面の始まり）
svg.append(hdim(X(8), X(111), oy1 - 58, oy1 - 4, "働き幅 103　＝ 1枚で張れる幅", ACC, 20, 700))
# 見える面 101
svg.append(hdim(X(8), X(109), oy1 + 12 * s1 + 44, oy1 + 12 * s1 + 4, "板の見える面 101", DIM, 17, 500, above=False))
# 目地 2 の印
svg.append(f'<circle cx="{X(110)}" cy="{oy1 + 2 * s1}" r="26" fill="none" stroke="{ACC}" stroke-width="2.2"/>')
svg.append(f'<text x="{X(110) + 34}" y="{oy1 - 16}" font-size="18" font-weight="700" fill="{ACC}">目地 2</text>')
# 厚さ
svg.append(vdim(X(-30) , oy1, oy1 + 12 * s1, "厚さ 12", DIM, 16, left=False))
svg.append(f'<text x="{X(-36)}" y="{oy1 + 12 * s1 + 96}" font-size="15" fill="#777">表（見える側）が上。板と板のあいだに 2mm の溝（目地）が通り、壁や天井に細い影のラインが出ます。</text>')

# ---- ② 目地まわりの拡大
s2 = 21.0
top2 = 545
svg.append(f'<text x="60" y="{top2}" font-size="22" font-weight="700" fill="{INK}">② 目地まわりの拡大</text>')
rx0, rx1 = 94.5, 118.5           # 表示範囲 mm
ox2 = 70 - rx0 * s2
oy2 = top2 + 95
svg.append(f'<defs><clipPath id="c2"><rect x="{ox2 + rx0 * s2}" y="{oy2 - 30}" width="{(rx1 - rx0) * s2}" height="{12 * s2 + 60}"/></clipPath></defs>')
svg.append(board(ox2, oy2, s2, 0, WOOD_A, "c2"))
svg.append(board(ox2, oy2, s2, 103, WOOD_B, "c2"))
svg.append(f'<rect x="{ox2 + rx0 * s2}" y="{oy2 - 30}" width="{(rx1 - rx0) * s2}" height="{12 * s2 + 60}" fill="none" stroke="#ccc" stroke-width="1" stroke-dasharray="5 4"/>')
X2 = lambda mm: ox2 + mm * s2
Y2 = lambda mm: oy2 + mm * s2
# 目地 2
svg.append(hdim(X2(109), X2(111), Y2(0) - 44, Y2(1) - 4, "目地 2", ACC, 20, 700))
# 実の差し込み・すきま
svg.append(f'<text x="{X2(106.3)}" y="{Y2(6.55)}" font-size="16" font-weight="700" fill="{INK}" text-anchor="middle">実</text>')
svg.append(f'<text x="{(X2(rx0) + X2(rx1)) / 2}" y="{Y2(12) + 62}" font-size="15" fill="#555" text-anchor="middle">右の板の「実（さね）」が左の板の「溝」に入り、表に 2mm の目地ができます</text>')
svg.append(vdim(X2(117.3), Y2(0), Y2(4), "目地の深さ 4", DIM, 15, left=False) if False else "")
svg.append(f'<text x="{X2(rx0) + 8}" y="{Y2(0) - 10}" font-size="14" fill="#888">左の板</text>')
svg.append(f'<text x="{X2(rx1) - 8}" y="{Y2(0) - 10}" font-size="14" fill="#888" text-anchor="end">右の板</text>')

# ---- ② 右側：説明
bx, by = 640, top2 + 30
items = [
    ("働き幅 103mm", "張ったときに1枚が受け持つ幅（目地2mmを含む）。枚数はこの幅で計算します。"),
    ("見える面 101mm", "板の表面の幅。両側の角は1mmの面取り（C1）。"),
    ("目透し（目地）2mm", "板と板のあいだの溝。下に実が見えるので、すき間から壁の下地は見えません。"),
    ("厚さ 12mm", "本実（ほんざね）加工で、となりの板と実と溝でかみ合います。"),
]
yy = by
for t, d in items:
    svg.append(f'<rect x="{bx}" y="{yy}" width="500" height="78" rx="10" fill="#faf6ef" stroke="#eadfcb"/>')
    svg.append(f'<text x="{bx + 18}" y="{yy + 30}" font-size="19" font-weight="700" fill="{ACC if "目地" in t or "働き" in t else INK}">{t}</text>')
    # 2行に折り返し（全角約27字）
    lines = [d[i:i + 27] for i in range(0, len(d), 27)]
    for k, ln in enumerate(lines[:2]):
        svg.append(f'<text x="{bx + 18}" y="{yy + 54 + k * 19}" font-size="14.5" fill="#555">{ln}</text>')
    yy += 90

# ---- ③ 1枚の加工寸法
s3 = 7.2
top3 = 1015
svg.append(f'<text x="60" y="{top3}" font-size="22" font-weight="700" fill="{INK}">③ 1枚の加工寸法</text>')
ox3 = 600 - 56.5 * s3
oy3 = top3 + 150
svg.append(board(ox3, oy3, s3, 0, WOOD_A))
X3 = lambda mm: ox3 + mm * s3
Y3 = lambda mm: oy3 + mm * s3
# 上側: 8 / 101 / 4
yd = oy3 - 50
svg.append(hdim(X3(0), X3(8), yd, Y3(T_TOP) - 4, "8", DIM, 15, ext2=Y3(1) - 4))
svg.append(hdim(X3(8), X3(109), yd, Y3(1) - 4, "面 101", DIM, 16))
svg.append(hdim(X3(109), X3(113), yd, Y3(1) - 4, "4", DIM, 15, ext2=Y3(G_BOT) - 4))
# 全幅 113（端から端まで）
svg.append(hdim(X3(0), X3(113), oy3 - 98, yd - 8, "全幅 113（板の端から端まで）", INK, 17, 700))
# 下側: 10 / 11
yb = Y3(12) + 46
svg.append(hdim(X3(0), X3(10), yb, Y3(T_BOT) + 4, "10", DIM, 15, above=False, ext2=Y3(12) + 4))
svg.append(hdim(X3(102), X3(113), yb, Y3(G_BOT) + 4, "11", DIM, 15, above=False, ext2=Y3(12) + 4))
svg.append(hdim(X3(102), X3(109), Y3(12) + 90, Y3(G_BOT) + 4, "溝の奥まで 7", DIM, 14, above=False, ext2=Y3(G_TOP) + 4))
# 縦: 厚12・実3.7・溝4
svg.append(vdim(X3(56), Y3(0), Y3(12), "12", DIM, 15, left=False))
svg.append(vdim(X3(-6), Y3(T_TOP), Y3(T_BOT), "実の厚さ 3.7", DIM, 14, left=True))
svg.append(vdim(X3(119), Y3(G_TOP), Y3(G_BOT), "溝の幅 4", DIM, 14, left=False))
svg.append(f'<text x="{X3(8) + 4}" y="{Y3(0) - 14}" font-size="13" fill="#777">C1</text>')
svg.append(f'<text x="{X3(109) - 22}" y="{Y3(0) - 14}" font-size="13" fill="#777">C1</text>')

svg.append(f'<text x="60" y="{H - 30}" font-size="15" fill="#888">株式会社林材木店　※天然木のため寸法には若干の誤差があります。</text>')
svg.append("</svg>")

p = OUT / "hameita_mesukashi_danmen.svg"
p.write_text("".join(svg), encoding="utf-8")
print(p)
