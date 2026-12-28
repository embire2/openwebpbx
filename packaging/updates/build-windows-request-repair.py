"""Build the narrowly scoped Windows updater repair from verified public releases."""
import argparse
import base64
import datetime as dt
import hashlib
import json
from pathlib import Path
import subprocess
from zipfile import ZipFile, ZIP_DEFLATED

def digest(data):
    return hashlib.sha256(data).hexdigest()

def checked(path, expected):
    with path.open("rb") as f:
        if hashlib.file_digest(f, "sha256").hexdigest() != expected:
            raise ValueError("Unexpected file hash for "+path.name)

def json_bytes(obj):
    return json.dumps(obj, sort_keys=True, separators=(",", ":")).encode("ascii")

def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--native", type=Path, required=True)
    ap.add_argument("--preview", type=Path, required=True)
    ap.add_argument("--key", type=Path, required=True)
    ap.add_argument("--out", type=Path, required=True)
    ap.add_argument("install29", type=Path)
    ap.add_argument("install35", type=Path)
    ap.add_argument("update35", type=Path)
    args = ap.parse_args()
    native = args.native
    root = Path(__file__).resolve().parents[2]
    scripts = root / "packaging/windows"
    script = scripts / "Repair-WindowsUpdates.ps1"
    inputs = json.loads((native / "source-inputs.json").read_text())
    proof = json.loads((native / "verification.json").read_text())
    if proof["version"] != "1.0.35" or proof["updater_checks"] != "passed" or len(inputs["source_inputs"]) < 40:
        raise ValueError("Missing Windows verification")
    for src in inputs["source_inputs"]:
        path = src["path"]
        if not path.startswith("platform/OpenWebPbx.Updater.Checks/"):
            checked(root/path, src["sha256"])
    hashes = {line.split(None,1)[1].strip().replace("\\","/"):line.split()[0].lower()
              for line in (native/"SHA256SUMS").read_text(encoding="utf-8-sig").splitlines()}
    for archive, sha in [
        (args.install29,"f3683b91832a1ff3d62c12174c0c1684979868313f97aa2850f9771c06bd2608"),
        (args.install35,"daa003e1fafdf8802d709129da12b9475a17915d51454c751ed009d1efa8296f"),
        (args.update35,"e49310c65b1e114b32f21f710c57f3d76824068b6a102890d7f194f9d1bd3ebc")]:
        checked(archive, sha)
    # The first test build may already be installed. Bind its exact bytes,
    # including the version-specific targets, before permitting migration.
    checked(args.preview, "7d4baf48894437146d3acaa665c5a6b29f3c8036c4bfc6ff294db5aaaa1feb42")
    with ZipFile(args.preview) as z:
        previous = json.loads(base64.b64decode(json.loads(z.read("repair.json"))["payload"]))
    now = dt.datetime.now(dt.UTC).replace(microsecond=0)
    def stamp(t):
        return t.isoformat().replace("+00:00","Z")
    guards = {f:digest((scripts/f).read_bytes()) for f in ("Restore-Gates.ps1","UpgradeRecovery.Common.ps1","File-Security.ps1")}
    manifest = dict(schema=1, kind="windows-updater-repair", product="openwebpbx",
                    repair_id="windows-requests-35-3", script_sha256=digest(script.read_bytes()),
                    published_at=stamp(now), expires_at=stamp(now+dt.timedelta(days=365)),
                    native_commit=inputs["source_commit"], guards=guards, versions={})
    files = {script.name:script.read_bytes()}
    for version, paths in [("1.0.29",[args.install29]),("1.0.35",[args.install35,args.update35])]:
        targets = manifest["versions"][version] = []
        prefix = "openwebpbx-"+version+"-windows-x64/"
        archives = [ZipFile(path) for path in paths]
        for name,sha in guards.items():
            if any(digest(z.read(prefix+name)) != sha for z in archives):
                raise ValueError("The installed guards must match")
        def add(dest, source, data, payload):
            prior, = [item["sha256"] for item in previous["versions"][version] if item["payload"] == payload]
            old = sorted({digest(z.read(prefix+source)) for z in archives} | {prior})
            if files.setdefault(payload, data) != data:
                raise ValueError("Conflicting repair file")
            targets.append(dict(destination=dest.replace("/","\\"), payload=payload,
                                original=old, preview=prior, sha256=digest(data)))
        for name in ["desktop/OpenWebPbx.Desktop.dll","desktop/MainPage.xbf",
                     "desktop/OpenWebPbx.Desktop.pri","updater/OpenWebPbx.Updater.dll"]:
            rel = ("legacy/" if version=="1.0.29" else "") + name
            checked(native/rel, hashes[rel])
            dest = name.replace("updater/", "updater/slots/"+version+"/")
            add(dest,name,(native/rel).read_bytes(),version+"/"+name)
        for name in ("resources/classes/pbx_updates.php","app/pbx_updates/index.php","app/pbx_updates/resources/install.sql"):
            add("web/"+name,"web/"+name,(root/name).read_bytes(),"web/"+name)
        name="Request-ServerUpdate.ps1"
        add("tools/"+name,name,(scripts/name).read_bytes(),name)
        name="Upgrade-OpenWebPBX.ps1"
        helper=(scripts/name).read_bytes()
        if version=="1.0.29":
            old=archives[0].read(prefix+name)
            def window(blob):
                return blob[blob.index(b"function CheckWindow {"):blob.index(b"function CheckIdle {")]
            marker=b"   $delegationExit=Invoke-OpenWebUpgradeDelegation "
            if old.count(marker)!=1 or b"windows_auto_consent" not in window(helper):
                raise ValueError("Unexpected helper layout")
            helper=old.replace(window(old),window(helper)).replace(marker,b"   if($Automatic -and !$Check){CheckWindow}\n"+marker)
        add("tools/"+name,name,helper,version+"/"+name)
        for z in archives:
            z.close()
    payload=json_bytes(manifest)
    signature=subprocess.check_output(["openssl","dgst","-sha256","-sign",args.key],input=payload)
    pubkey = root/"packaging/updates/release-public.pem"
    import tempfile
    with tempfile.NamedTemporaryFile() as sig:
        sig.write(signature)
        sig.flush()
        subprocess.run(["openssl","dgst","-sha256","-verify",pubkey,"-signature",sig.name],input=payload,check=True)
    files["repair.json"]=json_bytes(dict(key_id="release-2026-a",payload=base64.b64encode(payload).decode(),
                                        signature=base64.b64encode(signature).decode()))
    with ZipFile(args.out,"x",compression=ZIP_DEFLATED) as bundle:
        for path,data in sorted(files.items()):
            bundle.writestr(path,data)
    with ZipFile(args.out) as z:
        for name,data in files.items():
            if z.read(name)!=data:
                raise ValueError(name)
    print(digest(args.out.read_bytes()),args.out.name)

if __name__=="__main__":
    main()
