#!/usr/bin/env python3
"""Create a new build tree from a clean v1.24.4 or R4 gateway source tree."""
import argparse
import hashlib
from pathlib import Path
import shutil
import subprocess

ROOT = Path(__file__).resolve().parent
# Original v1.24.4 and the approved R4 registration files, respectively.
INPUTS = {
    "bsc": ("65292a83f486ced9129f884271993dac2a59868078db8a96238ea46d4c4981a7", "36d12296918513bca73cc8d59b0ad7f48b5bd68c0657aad6d94059049281b4e6"),
    "ethereum": ("4216ab4731a96b038534dedaf7deebaa1dbb26b96a596f7d245cdf6a2e867c2b", "d4d7fb8a350c93bf3b8be3c83d4db2e418321c8ed44913dc3f0b019e6b16a092"),
    "polygon": ("2b1ec519e494d34b9bde41a7fc07a94e25cb8dba54e0fbb3a4c7de34116b15bd", "aae97bec300f69c0e3c29f4052ba27f985c929568b41cc72b6ae2d8c6cce2d6b"),
    "tron": ("5b1c942d8d50ebdcd3954c88225a0f3e02c64df75f5e6487bec5e5674337fe26",) * 2,
}


def once(s, before, after):
    if s.count(before) != 1:
        raise ValueError("unexpected gateway integration point")
    return s.replace(before, after)


def build(src, out):
    src, out = src.resolve(), out.resolve()
    if out.exists() or src in out.parents or (src / "app/rpcpool").exists():
        raise ValueError("use a clean source tree and a fresh sibling output")
    r4 = (src / "app/task/evm_scan.go").is_file()
    files = {}
    for network, versions in INPUTS.items():
        path = Path("app/task") / (network + ".go")
        data = (src / path).read_bytes()
        if hashlib.sha256(data).hexdigest() != versions[int(r4)]:
            raise ValueError("unknown gateway input: " + str(path))
        lib = '"github.com/v03413/bepusdt/app/utils"'
        text = once(data.decode(), lib, '"github.com/v03413/bepusdt/app/rpcpool"\n\t' + lib)
        if network != "tron":
            text = once(text, "utils.NewHttpClient()", 'rpcpool.HTTP(utils.NewHttpClient(), "' + network + '")')
        else:
            text = once(text, "var conn *grpc.ClientConn", "var conn grpc.ClientConnInterface")
            text = once(text, "client() (*grpc.ClientConn, error)", "client() (grpc.ClientConnInterface, error)")
            anchor = "var endpoint = model.Endpoint(conf.Tron)"
            text = once(text, anchor, anchor + """
    if client, handled, err := rpcpool.TRON(endpoint, model.GetTronGridApiKeys()); handled {
        return client, err
    }""")
        files[path] = subprocess.run(["gofmt"], input=text.encode(), stdout=subprocess.PIPE, check=True).stdout
    out.mkdir(mode=0o700)
    for name in ("go.mod", "go.sum", "LICENSE"):
        shutil.copy2(src / name, out / name)
    for name in ("app", "main", "static"):
        shutil.copytree(src / name, out / name)
    shutil.copytree(ROOT / "rpcpool", out / "app/rpcpool", ignore=shutil.ignore_patterns(".*"))
    for path, data in files.items():
        (out / path).write_bytes(data)
    print("Prepared", "R4" if r4 else "v1.24.4", "with four RPC clients")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    build(args.source, args.output)
