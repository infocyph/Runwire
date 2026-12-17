"""Exercise real inherited kernel sockets via fork and exec, not simulated PHP resources."""

import fcntl
import os
import socket
import shutil
import time
from pathlib import Path
import sys


def launch(extension, descriptors, parameters, mode="exchange", wrong_pid=False, exercise_parent=None):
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
            exercise_parent()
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


def exercise(extension, family, host):
    family_tag = 6 if family == socket.AF_INET6 else 4
    tmp = Path(f"/tmp/runwire-activation-{os.getpid()}-{family_tag}")
    tmp.mkdir(mode=0o700)
    try:
        path = str(tmp / "service.sock")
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
            launch(extension, descriptors, parameters, "reject", wrong_pid=True)
            launch(extension, [tcp.fileno(), tcp.fileno(), unix.fileno()],
                   parameters, "duplicate")
            with open(os.devnull, "r") as ordinary:
                launch(extension, [ordinary.fileno(), udp.fileno(), unix.fileno()], parameters, "reject")
            launch(extension, descriptors, parameters)

            def managed_exchange():
                with socket.create_connection((host, tcp.getsockname()[1]), timeout=3) as client:
                    client.sendall(b"GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n")
                    response = b""
                    while chunk := client.recv(4096):
                        response += chunk
                        if len(response) > 65536:
                            raise RuntimeError("unexpected managed HTTP response size")
                    if b"runtime-http" not in response:
                        raise RuntimeError("managed inherited HTTP response failed")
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

            launch(extension, descriptors, parameters, "runtime", exercise_parent=managed_exchange)
            if not Path(path).is_socket():
                raise RuntimeError("inherited Unix path was removed by Runwire")
    finally:
        shutil.rmtree(tmp)


if __name__ == "__main__":
    extension = str(Path(sys.argv[1]).resolve(strict=True))
    exercise(extension, socket.AF_INET, "127.0.0.1")
    exercise(extension, socket.AF_INET6, "::1")
