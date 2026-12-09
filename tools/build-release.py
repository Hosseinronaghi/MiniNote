#!/usr/bin/env python3
"""Build a signed MiniNote ZIP with a complete payload hash map."""
from pathlib import Path
import hashlib,json,zipfile,os,base64
from cryptography.hazmat.primitives import serialization
root=Path(__file__).resolve().parent.parent
manifest_path=root/'update-manifest.json'
manifest=json.loads(manifest_path.read_text())
manifest['files']={}
files=sorted(p for p in root.rglob('*') if p.is_file() and not {'.git','releases','__pycache__'}.intersection(p.relative_to(root).parts))
for path in files:
    relative=path.relative_to(root).as_posix()
    if path==manifest_path or relative=='update-manifest.sig':continue
    manifest['files'][relative]=hashlib.sha256(path.read_bytes()).hexdigest()
manifest_path.write_text(json.dumps(manifest,ensure_ascii=False,indent=2)+'\n')
key_path=os.environ.get('MININOTE_SIGNING_KEY')
if not key_path:raise RuntimeError('Set MININOTE_SIGNING_KEY to an external Ed25519 PKCS8 PEM file; never package the private key')
key_file=Path(key_path).resolve()
if root.resolve() in key_file.parents:raise RuntimeError('The private signing key must be outside the application directory')
key=serialization.load_pem_private_key(key_file.read_bytes(),password=None)
public=key.public_key().public_bytes(serialization.Encoding.Raw,serialization.PublicFormat.Raw)
keys=json.loads((root/'release-public-keys.json').read_text())
key_id=next((name for name,value in keys.items() if value==base64.b64encode(public).decode()),None)
if not key_id:raise RuntimeError('Signing public key is not in the release trust file')
sig=key.sign(b'MiniNote Update Manifest v1\n'+json.dumps(manifest,sort_keys=True,ensure_ascii=False,separators=(',',':')).encode())
(root/'update-manifest.sig').write_text(json.dumps({'algorithm':'Ed25519','key_id':key_id,'signature':base64.b64encode(sig).decode()},indent=2)+'\n')
manifest['files']['update-manifest.sig']=hashlib.sha256((root/'update-manifest.sig').read_bytes()).hexdigest()
manifest_path.write_text(json.dumps(manifest,ensure_ascii=False,indent=2)+'\n')
files=sorted(p for p in root.rglob('*') if p.is_file() and not {'.git','releases','__pycache__'}.intersection(p.relative_to(root).parts))
output=root.parent/('mininote-php-workspace-v'+manifest['version']+'.zip')
with zipfile.ZipFile(output,'w',zipfile.ZIP_DEFLATED) as archive:
    for path in files:archive.write(path,'mininote-app/'+path.relative_to(root).as_posix())
with zipfile.ZipFile(output) as archive:
    if archive.testzip() is not None:raise RuntimeError('ZIP failed consistency check')
print(output)
print('SHA-256: '+hashlib.sha256(output.read_bytes()).hexdigest())
