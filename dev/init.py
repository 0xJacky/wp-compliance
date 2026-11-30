#!/usr/bin/env python3
"""Generate credentials only for a disposable localhost development site."""
import pathlib,secrets
root=pathlib.Path(__file__).resolve().parent
env=root/'.env';password=root.parent/'tests/admin-password'
if not env.exists():
    env.write_text('DB_PASSWORD='+secrets.token_hex(20)+'\nDB_ROOT_PASSWORD='+secrets.token_hex(24)+'\n')
    env.chmod(0o600)
password.parent.mkdir(parents=True,exist_ok=True)
if not password.exists():
    password.write_text(secrets.token_urlsafe(20));password.chmod(0o600)
print('Local credentials ready. Admin password is in tests/admin-password; do not use in production.')
