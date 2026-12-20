"""Exercise real inherited kernel sockets via fork and exec, not simulated PHP resources."""

import fcntl
import json
import os
import re
import socket
import shutil
import signal
import ssl
import subprocess
import time
from pathlib import Path
import sys


def launch(extension, descriptors, parameters, mode="exchange", wrong_pid=False, exercise_parent=None, stop_after=False):
    identities = [f"socket:[{os.fstat(fd).st_ino}]" for fd in descriptors]
    duplicates = [fcntl.fcntl(fd, fcntl.F_DUPFD_CLOEXEC, 100) for fd in descriptors]
    pid = os.fork()
    if pid == 0:
        try:
            for index, fd in enumerate(duplicates):
                os.dup2(fd, index + 3, inheritable=True)
            for fd in duplicates:
                os.close(fd)
            env = dict(os.environ, LISTEN_PID=str(1 if wrong_pid else os.getpid()),
                       LISTEN_FDS=str(len(descriptors)))
            os.execvpe("php", ["php", "-d", f"extension={extension}",
                               "qa/native/socket_activation.php", mode,
                               *parameters, *identities], env)
        finally:
            os._exit(127)
    for fd in duplicates:
        os.close(fd)
    if exercise_parent is not None:
        try:
            exercise_parent(pid)
            if stop_after:
                os.kill(pid, signal.SIGTERM)
        except BaseException:
            os.kill(pid, 9)
            os.waitpid(pid, 0)
            raise
    deadline = time.monotonic() + 15
    while time.monotonic() < deadline:
        result, status = os.waitpid(pid, os.WNOHANG)
        if result:
            if status != 0:
                raise RuntimeError(f"activation fixture {mode} exited with wait status {status}")
            return
        time.sleep(0.02)
    os.kill(pid, 9)
    os.waitpid(pid, 0)
    raise TimeoutError("activation fixture exceeded its deadline")


def exercise(extension, family, host, prefork=False):
    family_tag = 6 if family == socket.AF_INET6 else 4
    tmp = Path(f"/tmp/runwire-activation-{os.getpid()}-{family_tag}")
    tmp.mkdir(mode=0o700)
    try:
        path = str(tmp / "service.sock")
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                        "-subj", "/CN=localhost", "-addext", "subjectAltName=DNS:localhost",
                        "-keyout", str(tmp / "key.pem"), "-out", str(tmp / "cert.pem")],
                       check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        tls_context = ssl.create_default_context(cafile=str(tmp / "cert.pem"))
        with socket.socket(family, socket.SOCK_STREAM) as tcp, \
                socket.socket(family, socket.SOCK_DGRAM) as udp, \
                socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as unix:
            tcp.bind((host, 0))
            tcp.listen(8)
            udp.bind((host, 0))
            unix.bind(path)
            unix.listen(8)

            parameters = [str(family_tag), str(tcp.getsockname()[1]),
                          str(udp.getsockname()[1]), str(os.getpid())]
            descriptors = [tcp.fileno(), udp.fileno(), unix.fileno()]
            if not prefork:
                launch(extension, descriptors, parameters, "reject", wrong_pid=True)
                launch(extension, [tcp.fileno(), tcp.fileno(), unix.fileno()],
                       parameters, "duplicate")
                with open(os.devnull, "r") as ordinary:
                    launch(extension, [ordinary.fileno(), udp.fileno(), unix.fileno()], parameters, "reject")
                launch(extension, descriptors, parameters)

            def secure_socket(alpn):
                tls_context.set_alpn_protocols([alpn])
                raw = socket.create_connection((host, tcp.getsockname()[1]), timeout=3)
                try:
                    client = tls_context.wrap_socket(raw, server_hostname="localhost")
                    if client.selected_alpn_protocol() != alpn:
                        client.close()
                        raise RuntimeError("inherited TLS lost ALPN")
                    return client
                except BaseException:
                    raw.close()
                    raise

            def tls_exchange():
                with socket.create_connection((host, tcp.getsockname()[1]), timeout=3) as clear:
                    clear.sendall(b"not a TLS handshake\r\n")
                    try:
                        if clear.recv(128):
                            raise RuntimeError("TLS activation sent plaintext response")
                    except ConnectionResetError:
                        pass
                with secure_socket("h2") as client:
                    client.sendall(b"hello")
                    reply = b""
                    while chunk := client.recv(128):
                        reply += chunk
                        if len(reply) > 128:
                            raise RuntimeError("unexpected TLS echo response size")
                    if reply != b"echo:hello":
                        raise RuntimeError("inherited TLS echo failed")

            def managed_http(encrypted):
                with (secure_socket("http/1.1") if encrypted else socket.create_connection((host, tcp.getsockname()[1]), timeout=3)) as client:
                    client.sendall(b"GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n")
                    response = b""
                    while chunk := client.recv(4096):
                        response += chunk
                        if len(response) > 65536:
                            raise RuntimeError("unexpected managed HTTP response size")
                    worker = re.search(rb"runtime-http:(\d+)", response)
                    if not worker:
                        raise RuntimeError("managed inherited HTTP response failed")
                    return int(worker[1])

            def managed_exchange(encrypted=False):
                worker = managed_http(encrypted)
                with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as client:
                    client.settimeout(3)
                    client.connect(path)
                    client.sendall(b"hello\n")
                    if client.makefile("rb").readline(128) != b"runtime-unix\n":
                        raise RuntimeError("managed inherited Unix response failed")
                with socket.socket(family, socket.SOCK_DGRAM) as client:
                    client.settimeout(3)
                    client.sendto(b"stop", udp.getsockname())
                    if client.recv(128) != b"runtime-udp":
                        raise RuntimeError("managed inherited UDP response failed")

                return worker

            def prefork_recycle(_pid):
                observed = {managed_exchange(True)}
                deadline = time.monotonic() + 8
                while len(observed) < 3 and time.monotonic() < deadline:
                    observed.add(managed_http(True))
                    time.sleep(0.02)
                assert len(observed) >= 3, "inherited HTTP workers did not recycle"

            def children(pid):
                return {int(value) for value in Path(f"/proc/{pid}/task/{pid}/children").read_text().split()}

            def await_replacement(pid, old):
                deadline = time.monotonic() + 8
                while time.monotonic() < deadline:
                    if len(children(pid)) >= 4 and not (children(pid) & old):
                        return
                    time.sleep(0.02)
                raise RuntimeError("inherited listeners did not replace their workers")

            def descriptor_count(pid):
                return len(list(Path(f"/proc/{pid}/fd").iterdir()))

            def await_descriptor_count(pid, expected):
                deadline = time.monotonic() + 8
                while time.monotonic() < deadline:
                    if descriptor_count(pid) == expected:
                        return
                    time.sleep(0.02)
                raise RuntimeError("inherited activation leaked supervisor descriptors across worker generations")

            def prefork_reload(pid):
                worker = managed_exchange(True)
                active = children(pid)
                assert len(active) >= 4 and worker in active, "fixture lacks its managed worker topology"
                descriptors = descriptor_count(pid)
                start = time.monotonic_ns()
                os.kill(pid, signal.SIGHUP)
                await_replacement(pid, active)
                worker = managed_exchange(True)
                await_descriptor_count(pid, descriptors)
                reload_ns = time.monotonic_ns() - start
                assert worker in children(pid), "reload exchange was not served by a managed worker"
                start = time.monotonic_ns()
                os.kill(worker, signal.SIGKILL)
                await_replacement(pid, {worker})
                managed_exchange(True)
                await_descriptor_count(pid, descriptors)
                print(json.dumps({"address_family": family_tag, "supervisor_descriptors": descriptors,
                                  "reload_ns": reload_ns, "worker_replacement_ns": time.monotonic_ns() - start}))

            if prefork:
                launch(extension, descriptors, parameters, "prefork-recycle-tls",
                       exercise_parent=prefork_recycle, stop_after=True)
                launch(extension, descriptors, parameters, "prefork-tls",
                       exercise_parent=prefork_reload, stop_after=True)
            else:
                launch(extension, descriptors, parameters, "runtime", exercise_parent=lambda _pid: managed_exchange())
                launch(extension, descriptors, parameters, "tls", exercise_parent=lambda _pid: tls_exchange())
                launch(extension, descriptors, parameters, "runtime-tls",
                       exercise_parent=lambda _pid: managed_exchange(True))
            if not Path(path).is_socket():
                raise RuntimeError("inherited Unix path was removed by Runwire")
    finally:
        shutil.rmtree(tmp)


if __name__ == "__main__":
    extension = str(Path(sys.argv[1]).resolve(strict=True))
    prefork = len(sys.argv) > 2 and sys.argv[2] == "prefork"
    exercise(extension, socket.AF_INET, "127.0.0.1", prefork)
    exercise(extension, socket.AF_INET6, "::1", prefork)
