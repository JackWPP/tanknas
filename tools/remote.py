#!/usr/bin/env python3
"""Small SSH/SFTP helper for the TankNAS deployment.

Usage:
  python3 tools/remote.py exec "<shell command>" [--timeout N] [--no-check]
  python3 tools/remote.py put <local> <remote>
  python3 tools/remote.py putdir <localdir> <remotedir>
  python3 tools/remote.py get <remote> <local>
"""
from __future__ import annotations

import os
import shlex
import sys
import tarfile
import tempfile

import paramiko

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ENV_FILE = os.path.join(ROOT, "tools", ".nas.env")


def load_env() -> dict[str, str]:
    env: dict[str, str] = {}
    with open(ENV_FILE, "r", encoding="utf-8") as fh:
        for line in fh:
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, val = line.split("=", 1)
            env[key.strip()] = val.strip()
    return env


def connect() -> paramiko.SSHClient:
    env = load_env()
    client = paramiko.SSHClient()
    client.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    key = os.path.expanduser(env.get("NAS_KEY", "~/.ssh/tanknas_nas"))
    kwargs = dict(
        hostname=env.get("NAS_HOST", "192.168.31.99"),
        port=int(env.get("NAS_PORT", "22")),
        username=env.get("NAS_USER", "root"),
        timeout=12,
        banner_timeout=15,
        auth_timeout=15,
        look_for_keys=False,
        allow_agent=False,
    )
    # Prefer key auth; fall back to password during the migration transition.
    if os.path.isfile(key):
        kwargs["key_filename"] = key
    else:
        kwargs["password"] = env.get("NAS_PASS", "")
    client.connect(**kwargs)
    return client


def run(command: str, timeout: float = 300, check: bool = True) -> int:
    client = connect()
    try:
        _, stdout, stderr = client.exec_command(command, timeout=timeout, get_pty=False)
        out = stdout.read().decode("utf-8", "replace")
        err = stderr.read().decode("utf-8", "replace")
        rc = stdout.channel.recv_exit_status()
        if out:
            sys.stdout.write(out)
            if not out.endswith("\n"):
                sys.stdout.write("\n")
        if err:
            sys.stderr.write(err)
            if not err.endswith("\n"):
                sys.stderr.write("\n")
        if check and rc != 0:
            sys.stderr.write(f"[remote] exit code {rc}\n")
        sys.stdout.flush()
        return rc
    finally:
        client.close()


def put(local: str, remote: str) -> None:
    client = connect()
    try:
        sftp = client.open_sftp()
        sftp.put(local, remote)
        sftp.close()
        print(f"put {local} -> {remote}")
    finally:
        client.close()


def putdir(localdir: str, remotedir: str) -> None:
    """Tar a local directory (contents, not the folder itself) and extract remotely."""
    localdir = os.path.abspath(localdir)
    if not os.path.isdir(localdir):
        raise SystemExit(f"not a directory: {localdir}")
    fd, archive = tempfile.mkstemp(prefix="tanknas-", suffix=".tgz")
    os.close(fd)
    try:
        with tarfile.open(archive, "w:gz") as tar:
            for name in sorted(os.listdir(localdir)):
                if name in (".git", "__pycache__"):
                    continue
                tar.add(os.path.join(localdir, name), arcname=name)
        remote_archive = f"/tmp/tanknas-deploy-{os.getpid()}.tgz"
        put(archive, remote_archive)
        cmd = (
            f"mkdir -p {shlex.quote(remotedir)} && "
            f"rm -rf {shlex.quote(remotedir)}/* && "
            f"tar -xzf {shlex.quote(remote_archive)} --no-same-owner --no-same-permissions -C {shlex.quote(remotedir)} && "
            f"rm -f {shlex.quote(remote_archive)}"
        )
        if run(cmd, timeout=180) != 0:
            raise SystemExit("remote extraction failed")
        print(f"putdir {localdir} -> {remotedir}")
    finally:
        try:
            os.unlink(archive)
        except OSError:
            pass


def get(remote: str, local: str) -> None:
    client = connect()
    try:
        sftp = client.open_sftp()
        sftp.get(remote, local)
        sftp.close()
        print(f"get {remote} -> {local}")
    finally:
        client.close()


def main(argv: list[str]) -> int:
    if len(argv) < 3:
        print(__doc__)
        return 2
    cmd = argv[1]
    if cmd == "exec":
        timeout = 300.0
        check = True
        args = argv[2:]
        rest: list[str] = []
        i = 0
        while i < len(args):
            if args[i] == "--timeout":
                timeout = float(args[i + 1])
                i += 2
                continue
            if args[i] == "--no-check":
                check = False
                i += 1
                continue
            rest.append(args[i])
            i += 1
        return run(rest[0], timeout=timeout, check=check)
    if cmd == "put":
        put(argv[2], argv[3])
        return 0
    if cmd == "putdir":
        putdir(argv[2], argv[3])
        return 0
    if cmd == "get":
        get(argv[2], argv[3])
        return 0
    print(__doc__)
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv))
