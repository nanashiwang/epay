"""Check the independent BEpusdt admin patch or a compiled web/dist. No downloads."""
import argparse
from hashlib import sha256
from html.parser import HTMLParser
from pathlib import Path
import subprocess
import tempfile

BASE = "8a91be6a155c28cc07db18aaad0ecd06aae71582"
HERE = Path(__file__).resolve().parent


def check_patch(repo):
    source = subprocess.check_output(
        ["git", "--no-lazy-fetch", "show", BASE + ":web/index.html"], cwd=repo
    )
    with tempfile.TemporaryDirectory(prefix="epay-admin-") as tmp:
        page = Path(tmp) / "web/index.html"
        page.parent.mkdir()
        page.write_bytes(source)
        patch = str(HERE / "admin-loading.patch")
        apply = ["git", "apply", "--whitespace=error-all"]
        paths = subprocess.check_output([*apply, "--numstat", patch], cwd=tmp)
        if [line.split(b"\t")[-1] for line in paths.splitlines()] != [b"web/index.html"]:
            raise ValueError("Patch must touch only web/index.html")
        subprocess.run([*apply, "--check", patch], check=True, cwd=tmp)
        subprocess.run([*apply, patch], check=True, cwd=tmp)
        html = page.read_text(encoding="utf-8")
        if '/assets/css/loading.css' in html or not all(
            f'class="{name}"' in html for name in ("loading-page", "dc-loader")
        ):
            raise ValueError("Unexpected initial loader")
        subprocess.run([*apply, "--reverse", patch], check=True, cwd=tmp)
        if page.read_bytes() != source:
            raise ValueError("Patch did not restore the original bytes")
    print("PASS web/index.html patch and reverse", sha256(Path(patch).read_bytes()).hexdigest())


class References(HTMLParser):
    def __init__(self):
        super().__init__()
        self.paths = []

    def handle_starttag(self, tag, attrs):
        if tag in ("link", "script"):
            url = dict(attrs).get("href" if tag == "link" else "src")
            if url:
                self.paths.append(url)


def check_assets(dist):
    refs = References()
    refs.feed((dist / "secure.html").read_text(encoding="utf-8"))
    refs.close()
    root = (dist / "assets").resolve()
    if not all(any(url.endswith(ext) for url in refs.paths) for ext in (".js", ".css")):
        raise ValueError("Missing built JS or CSS entry")
    for url in refs.paths:
        prefix = "/secure/assets/"
        target = (root / url[len(prefix):]).resolve()
        if not (url.startswith(prefix) and root in target.parents and target.is_file()):
            raise ValueError(f"Unserved static reference: {url}")
    print("PASS all", len(refs.paths), "static references in secure.html")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("mode", choices=("patch", "dist"))
    parser.add_argument("--repo", type=Path, default=HERE.parents[2])
    parser.add_argument("--dist", type=Path)
    args = parser.parse_args()
    try:
        if args.mode == "patch":
            check_patch(args.repo)
        elif args.dist:
            check_assets(args.dist)
        else:
            parser.error("dist requires --dist <web/dist>")
    except (ValueError, OSError, subprocess.CalledProcessError) as error:
        parser.exit(1, f"FAIL {error}\n")
