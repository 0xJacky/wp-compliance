from pathlib import Path
import hashlib,re
import sys
assets=Path(__file__).resolve().parents[1]/(sys.argv[1] if len(sys.argv)>1 else 'plugin/assets')
for name in ('admin.css','admin.js','phone.css','phone.js','images.css','images.js','editor.js'):
 source=assets/name;digest=hashlib.sha256(source.read_bytes()).hexdigest()[:12]
 target=assets/(source.stem+'.'+digest+source.suffix)
 for old in assets.iterdir():
  if re.fullmatch(re.escape(source.stem)+r'\.[0-9a-f]{12}'+re.escape(source.suffix),old.name) and old!=target:old.unlink()
 target.write_bytes(source.read_bytes());print(target.name)
