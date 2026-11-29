"""Unit tests for the print image preparation, bin/booth-print-image (FSD §8b).

T-8b-b (FR-8b.2): landscape 3:2, landscape 4:3 and portrait photos are filled
into 1248 x 1871 without bars and without changing the aspect ratio.
T-8b-e (FR-8b.3): on a fixed photo set (incl. EXIF orientation 6 and an
embedded Adobe RGB profile) the output equals the B-1 reference implementation
(testing/bench/prescale-for-selphy.py) within 1 per channel.

The photos are made here, from fixed seeds, so the set is the same on every
run; the Adobe RGB profile is a matrix/TRC ICC v2 profile with the Adobe RGB
(1998) primaries, white point and gamma, written by `adobe_rgb_icc()`.

Run: python3 -m unittest discover -s testing/unit   (needs Pillow)
"""

import importlib.machinery
import importlib.util
import io
import json
import random
import struct
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

from PIL import Image, ImageChops, ImageCms, ImageStat

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "bin" / "booth-print-image"
REFERENCE = ROOT / "testing" / "bench" / "prescale-for-selphy.py"
PAGE = (1248, 1871)


def load_module(name, path):
    loader = importlib.machinery.SourceFileLoader(name, str(path))
    spec = importlib.util.spec_from_loader(name, loader)
    mod = importlib.util.module_from_spec(spec)
    loader.exec_module(mod)
    return mod


reference = load_module("prescale_reference", REFERENCE)
booth = load_module("booth_print_image", SCRIPT)


def photo(width, height, seed):
    """A photo-like test image: smooth gradients plus fine noise up to every edge."""
    rnd = random.Random(seed)
    small = Image.frombytes("RGB", (32, 24), rnd.randbytes(32 * 24 * 3))
    base = small.resize((width, height), Image.Resampling.BICUBIC)
    noise = Image.frombytes("RGB", (width, height), rnd.randbytes(width * height * 3))
    return Image.blend(base, noise, 0.25)


def s15f16(v):
    return struct.pack(">i", round(v * 65536))


def adobe_rgb_icc():
    """An ICC v2 RGB display profile with the Adobe RGB (1998) colourants (D50), gamma 563/256."""

    def xyz(x, y, z):
        return b"XYZ " + b"\0" * 4 + s15f16(x) + s15f16(y) + s15f16(z)

    def text(t):
        return b"text" + b"\0" * 4 + t.encode("ascii") + b"\0"

    def desc(t):
        a = t.encode("ascii") + b"\0"
        return (
            b"desc"
            + b"\0" * 4
            + struct.pack(">I", len(a))
            + a
            + b"\0" * 8  # unicode: language, count 0
            + b"\0" * 3  # scriptcode: code, count
            + b"\0" * 67
        )

    curve = (
        b"curv" + b"\0" * 4 + struct.pack(">I", 1) + struct.pack(">H", 0x0233) + b"\0\0"
    )
    tags = [
        (b"desc", desc("Adobe RGB (1998) compatible test profile")),
        (b"cprt", text("No copyright, test data")),
        (b"wtpt", xyz(0.9642, 1.0, 0.8249)),
        (b"rXYZ", xyz(0.6097, 0.3111, 0.0195)),
        (b"gXYZ", xyz(0.2053, 0.6257, 0.0609)),
        (b"bXYZ", xyz(0.1492, 0.0632, 0.7446)),
        (b"rTRC", curve),
        (b"gTRC", curve),
        (b"bTRC", curve),
    ]
    offset = 128 + 4 + 12 * len(tags)
    table, data = b"", b""
    for sig, body in tags:
        while (offset + len(data)) % 4:
            data += b"\0"
        table += sig + struct.pack(">II", offset + len(data), len(body))
        data += body
    size = offset + len(data)
    header = (
        struct.pack(">I", size)
        + b"\0" * 4
        + struct.pack(">I", 0x02100000)
        + b"mntr"
        + b"RGB "
        + b"XYZ "
        + b"\0" * 12
        + b"acsp"
        + b"\0" * 4 * 6
        + b"\0" * 4
        + s15f16(0.9642)
        + s15f16(1.0)
        + s15f16(0.8249)
        + b"\0" * 4
        + b"\0" * 44
    )
    assert len(header) == 128
    return header + struct.pack(">I", len(tags)) + table + data


def max_diff(a, b):
    return max(hi for _, hi in ImageChops.difference(a, b).getextrema())


class Case:
    def __init__(self, tmp, name, image, **save):
        self.path = Path(tmp) / (name + ".jpg")
        image.save(self.path, "JPEG", quality=92, **save)


def run_script(src, dst):
    r = subprocess.run(
        [sys.executable, str(SCRIPT), str(src), str(dst)],
        capture_output=True,
        text=True,
        check=False,
    )
    return r


class PrintImageTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        t = cls.tmp.name
        exif = Image.Exif()
        exif[0x0112] = 6  # Orientation: rotate 90 CW to display
        cls.cases = {
            # The booth camera's size (FSD §8b.1).
            "landscape-3x2": Case(t, "landscape-3x2", photo(4509, 3052, 1)),
            "landscape-4x3": Case(t, "landscape-4x3", photo(4000, 3000, 2)),
            "portrait-2x3": Case(t, "portrait-2x3", photo(2000, 3000, 3)),
            # Camera held upright: landscape pixels, orientation 6, displayed portrait.
            "exif-6": Case(t, "exif-6", photo(4509, 3052, 4), exif=exif),
            "adobe-rgb": Case(
                t, "adobe-rgb", photo(4509, 3052, 5), icc_profile=adobe_rgb_icc()
            ),
        }

    @classmethod
    def tearDownClass(cls):
        cls.tmp.cleanup()

    def prepare(self, name):
        src = self.cases[name].path
        dst = Path(self.tmp.name) / (name + ".png")
        r = run_script(src, dst)
        self.assertEqual(r.returncode, 0, r.stderr)
        return Image.open(dst), json.loads(r.stdout), dst

    def reference(self, name):
        dst = Path(self.tmp.name) / (name + ".ref.png")
        reference.prescale(str(self.cases[name].path), str(dst))
        return Image.open(dst)

    # T-8b-b (FR-8b.2)
    def test_fills_the_raster_without_bars_or_distortion(self):
        for name in ("landscape-3x2", "landscape-4x3", "portrait-2x3"):
            with self.subTest(name):
                im, report, _ = self.prepare(name)
                self.assertEqual(im.size, PAGE)
                self.assertEqual(im.mode, "RGB")
                self.assertEqual(tuple(round(d) for d in im.info["dpi"]), (300, 300))
                x0, y0, x1, y1 = report["crop"]
                aspect = (x1 - x0) / (y1 - y0)
                self.assertLess(abs(aspect / (PAGE[0] / PAGE[1]) - 1), 0.001, report)
                rgb = im.convert("RGB")
                edges = {
                    "top": rgb.crop((0, 0, PAGE[0], 1)),
                    "bottom": rgb.crop((0, PAGE[1] - 1, PAGE[0], PAGE[1])),
                    "left": rgb.crop((0, 0, 1, PAGE[1])),
                    "right": rgb.crop((PAGE[0] - 1, 0, PAGE[0], PAGE[1])),
                }
                for edge, strip in edges.items():
                    colours = strip.getcolors(maxcolors=PAGE[0] * PAGE[1])
                    self.assertGreater(
                        len(colours), 1, "uniform %s edge (a bar)" % edge
                    )

    # T-8b-b (FR-8b.2)
    def test_crop_box_aspect_for_many_sizes(self):
        target = PAGE[0] / PAGE[1]
        for w, h in (
            (4509, 3052),
            (6000, 4000),
            (4000, 3000),
            (3052, 4509),
            (1920, 1080),
            (1000, 1000),
        ):
            with self.subTest(size=(w, h)):
                if w > h:
                    w, h = h, w  # the script crops after the rotation to portrait
                x0, y0, x1, y1 = booth.crop_box(w, h)
                self.assertTrue(0 <= x0 < x1 <= w and 0 <= y0 < y1 <= h)
                self.assertLess(abs((x1 - x0) / (y1 - y0) / target - 1), 0.001)
                self.assertTrue(x1 - x0 == w or y1 - y0 == h, "crop shrinks both axes")

    # T-8b-e (FR-8b.3)
    def test_equals_the_reference_implementation(self):
        for name in self.cases:
            with self.subTest(name):
                im, _, _ = self.prepare(name)
                ref = self.reference(name)
                self.assertEqual(im.size, ref.size)
                self.assertLessEqual(max_diff(im.convert("RGB"), ref.convert("RGB")), 1)

    # T-8b-e (FR-8b.3)
    def test_exif_orientation_is_applied(self):
        im, _, _ = self.prepare("exif-6")
        upright = Path(self.tmp.name) / "exif-6-upright.jpg"
        src = Image.open(self.cases["exif-6"].path)
        src.transpose(Image.Transpose.ROTATE_270).save(upright, "JPEG", quality=100)
        r = run_script(upright, Path(self.tmp.name) / "exif-6-upright.png")
        self.assertEqual(r.returncode, 0, r.stderr)
        expected = Image.open(Path(self.tmp.name) / "exif-6-upright.png")
        ignored = Image.open(self.cases["exif-6"].path)
        ignored.info.pop("exif", None)
        ignored_out = booth.prepare(
            ignored.convert("RGB").transpose(Image.Transpose.ROTATE_90)
        )[0]

        def mean(a, b):
            return ImageStat.Stat(ImageChops.difference(a, b).convert("L")).mean[0]

        self.assertLess(
            mean(im, expected), 2.0, "orientation 6 not applied like a rotated original"
        )
        self.assertGreater(
            mean(im, ignored_out), 10.0, "output equals the unrotated image"
        )

    # T-8b-e (FR-8b.3)
    def test_icc_profile_is_converted_to_srgb(self):
        im, report, _ = self.prepare("adobe-rgb")
        self.assertTrue(report["icc"])
        stripped = Path(self.tmp.name) / "adobe-rgb-stripped.jpg"
        Image.open(self.cases["adobe-rgb"].path).save(
            stripped, "JPEG", quality=92, icc_profile=None
        )
        r = run_script(stripped, Path(self.tmp.name) / "adobe-rgb-stripped.png")
        self.assertEqual(r.returncode, 0, r.stderr)
        plain = Image.open(Path(self.tmp.name) / "adobe-rgb-stripped.png")
        self.assertGreater(max_diff(im, plain), 10, "the embedded profile was ignored")
        # The test profile is a valid one that lcms accepts.
        ImageCms.ImageCmsProfile(io.BytesIO(adobe_rgb_icc()))

    # FR-8b.4 input side: the script's answer for an unreadable image.
    def test_unreadable_input(self):
        bad = Path(self.tmp.name) / "broken.jpg"
        bad.write_bytes(b"\xff\xd8\xff\xe0 not a jpeg")
        for src in (bad, Path(self.tmp.name) / "missing.jpg"):
            with self.subTest(str(src.name)):
                r = run_script(src, Path(self.tmp.name) / "out.png")
                self.assertEqual(r.returncode, 1)
                self.assertTrue(r.stderr.startswith("unreadable: "), r.stderr)


if __name__ == "__main__":
    unittest.main()
