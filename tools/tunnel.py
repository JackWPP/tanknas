#!/usr/bin/env python3
"""Local port forward to the NAS webGUI (through SSH, appears as 127.0.0.1).

Unraid's nginx trusts 127.0.0.1, which makes this a convenient (and safe on the
NAS side) development/test channel: http://127.0.0.1:8080/... behaves as if the
request came from the NAS itself.

Usage: python3 tools/tunnel.py [local_port]
"""
from __future__ import annotations

import select
import socket
import socketserver
import sys
import threading

import paramiko

from remote import connect

DEST = ("127.0.0.1", 80)


class Forwarder(socketserver.BaseRequestHandler):
    def handle(self) -> None:
        ssh = self.server.ssh  # type: ignore[attr-defined]
        try:
            chan = ssh.get_transport().open_channel(
                "direct-tcpip", DEST, self.request.getpeername()
            )
        except Exception as exc:  # noqa: BLE001
            print(f"[tunnel] open_channel failed: {exc}", file=sys.stderr)
            return
        try:
            while True:
                r, _, _ = select.select([self.request, chan], [], [], 60)
                if self.request in r:
                    data = self.request.recv(65536)
                    if not data:
                        break
                    chan.sendall(data)
                if chan in r:
                    data = chan.recv(65536)
                    if not data:
                        break
                    self.request.sendall(data)
        except Exception:  # noqa: BLE001
            pass
        finally:
            try:
                chan.close()
            except Exception:  # noqa: BLE001
                pass


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


def main() -> None:
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 8080
    ssh = connect()
    transport = ssh.get_transport()
    transport.set_keepalive(30)
    srv = Server(("127.0.0.1", port), Forwarder)
    srv.ssh = ssh  # type: ignore[attr-defined]
    print(f"[tunnel] http://127.0.0.1:{port}/ -> {DEST[0]}:{DEST[1]} via {ssh.get_transport().remote_version}", flush=True)
    try:
        srv.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        srv.shutdown()
        ssh.close()


if __name__ == "__main__":
    main()
