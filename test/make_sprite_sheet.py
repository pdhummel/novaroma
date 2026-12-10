#!/usr/bin/env python3
"""Slice img/action-tiles.png into its 4x2 sprite cells and lay them out in
ForumBoard action order with labels. This is a visual proof that:
  - the sprite is a clean 4x2 grid, and
  - each action maps to the correct cell (the same mapping the CSS
    background-position formula in novaroma.css relies on).
The per-tile board position (left/top) is verified separately by the PHP tests
and by test-tiles.html (browser render).
"""
import os
from PIL import Image, ImageDraw

proj = "/home/phummel/work/projects/bga/novaroma"
sprite = os.path.join(proj, "img/action-tiles.png")

im = Image.open(sprite).convert("RGBA")
W, H = im.size
COLS, ROWS = 4, 2
cw, ch = W // COLS, H // ROWS

# Action order matches ForumBoard::TILES (row-major over the 4x2 sprite).
actions = [
    ("Recruit", 0, 0), ("Build", 1, 0), ("Produce", 2, 0), ("Sail", 3, 0),
    ("Race", 0, 1), ("Petition", 1, 1), ("Trade", 2, 1), ("Upgrade", 3, 1),
]

pad = 18
label_h = 26
cols_in_sheet = 4
rows_in_sheet = 2
sheet_w = cols_in_sheet * (cw + pad) + pad
sheet_h = rows_in_sheet * (ch + pad + label_h) + pad
sheet = Image.new("RGBA", (sheet_w, sheet_h), (30, 30, 30, 255))
d = ImageDraw.Draw(sheet)

for i, (name, col, row) in enumerate(actions):
    cell = im.crop((col * cw, row * ch, col * cw + cw, row * ch + ch))
    gx = i % cols_in_sheet
    gy = i // cols_in_sheet
    px = pad + gx * (cw + pad)
    py = pad + gy * (ch + pad + label_h)
    # background-position % values the CSS formula (col*100/(COLS-1), row*100/(ROWS-1))
    bxp = round(col * 100 / (COLS - 1), 2) if COLS > 1 else 0.0
    byp = round(row * 100 / (ROWS - 1), 2) if ROWS > 1 else 0.0
    d.text((px, py),
           "{}  col={} row={}  bg=({}%,{}%)".format(name, col, row, bxp, byp),
           fill=(255, 255, 255, 255))
    sheet.paste(cell, (px, py + label_h), cell)
    d.rectangle([px, py + label_h, px + cw - 1, py + ch + label_h - 1],
                outline=(255, 60, 60, 255), width=2)

out = os.path.join(proj, "test-forum-sprite-cells.png")
sheet.save(out)
print("SAVED", out, sheet.size)
print("sprite", (W, H), "cell", (cw, ch))
