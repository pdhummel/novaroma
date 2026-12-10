#!/usr/bin/env python3
"""Verify img/action-tiles.png is a clean 4x2 grid of 8 DISTINCT cells.
This backs the assumption that mapping each action to a unique (col,row) and
showing it via CSS background-position yields 8 different-looking tiles.
"""
import os
import zlib
from PIL import Image

proj = "/home/phummel/work/projects/bga/novaroma"
im = Image.open(os.path.join(proj, "img/action-tiles.png")).convert("RGBA")
W, H = im.size
COLS, ROWS = 4, 2
cw, ch = W // COLS, H // ROWS

names = [
    ("Recruit", 0, 0), ("Build", 1, 0), ("Produce", 2, 0), ("Sail", 3, 0),
    ("Race", 0, 1), ("Petition", 1, 1), ("Trade", 2, 1), ("Upgrade", 3, 1),
]

digests = {}
print("sprite {}x{}, cell {}x{}".format(W, H, cw, ch))
for name, col, row in names:
    cell = im.crop((col * cw, row * ch, col * cw + cw, row * ch + ch))
    px = list(cell.getdata())
    # mean color + a content hash to detect duplicates / blank cells
    n = len(px)
    mean = tuple(round(sum(p[i] for p in px) / n, 1) for i in range(4))
    digest = zlib.crc32(cell.tobytes())
    nonblank = sum(1 for p in px if p[3] > 10)  # alpha>10 => has content
    digests[digest] = digests.get(digest, 0) + 1
    print("{:9s} col={} row={} meanRGBA={} nonblank={:>7} crc={}".format(
        name, col, row, mean, nonblank, digest))

# The 8 cells must be distinct (the core assumption for the CSS approach).
assert len(digests) == 8, "expected 8 distinct cells, got %d unique digests" % len(digests)
# Note: the CSS approach uses PERCENTAGE background-position (background-size:
# 400% 200%), so the sprite does NOT need to be pixel-exactly divisible by 4x2;
# a 1-2px remainder is harmless. We just report it.
rx, ry = W % COLS, H % ROWS
if rx or ry:
    print("note: sprite not pixel-exactly divisible by 4x2 (remainder {}x{}px) "
          "- harmless for percentage-based background-position".format(rx, ry))
print("\nOK: 8 distinct cells in a 4x2 grid")
