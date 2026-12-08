"""Nuclei-Release von GitHub laden, gegen die Prüfsummen des Releases verifizieren und entpacken (nur im Build)."""

import hashlib
import io
import os
import sys
import urllib.request
import zipfile

version, arch, target = sys.argv[1].lstrip("v"), sys.argv[2], sys.argv[3]
base = f"https://github.com/projectdiscovery/nuclei/releases/download/v{version}"
name = f"nuclei_{version}_linux_{arch}.zip"


def fetch(url: str) -> bytes:
    with urllib.request.urlopen(url, timeout=120) as response:
        return response.read()


checksums = dict(line.split()[::-1] for line in fetch(f"{base}/nuclei_{version}_checksums.txt").decode().splitlines() if line.strip())
archive = fetch(f"{base}/{name}")
digest = hashlib.sha256(archive).hexdigest()
if checksums.get(name) != digest:
    sys.exit(f"Prüfsumme von {name} stimmt nicht: {digest} != {checksums.get(name)}")

os.makedirs(target, exist_ok=True)
with zipfile.ZipFile(io.BytesIO(archive)) as zf:
    with zf.open("nuclei") as src, open(os.path.join(target, "nuclei"), "wb") as dst:
        dst.write(src.read())
os.chmod(os.path.join(target, "nuclei"), 0o755)
print(f"nuclei {version} ({arch}) installiert, sha256 {digest}")
