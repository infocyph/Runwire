import os
import signal
import struct
import sys
import termios
import fcntl
import time


def dimensions():
    rows, columns, _, _ = struct.unpack("HHHH", fcntl.ioctl(0, termios.TIOCGWINSZ, bytes(8)))
    return f"{rows}:{columns}"


def main():
    assert all(os.isatty(fd) for fd in (0, 1, 2))
    assert os.getsid(0) == os.getpid() == os.getpgrp() == os.tcgetpgrp(0)
    if sys.argv[1] == "short":
        assert dimensions() == "24:80"
        print("READY", flush=True)
        return
    if sys.argv[1] == "overflow":
        while True:
            os.write(1, b"x" * 4096)
    if sys.argv[1] == "wait":
        print("READY", flush=True)
        time.sleep(60)
        return
    signal.signal(signal.SIGWINCH, lambda *_: print("RESIZED:" + dimensions(), flush=True))
    def interrupted(*_):
        print("INTERRUPTED", flush=True)
        sys.exit(0)
    signal.signal(signal.SIGINT, interrupted)
    print("READY:" + dimensions(), flush=True)
    print("MERGED", file=sys.stderr, flush=True)
    print("INPUT:" + sys.stdin.readline().strip(), flush=True)
    while True:
        signal.pause()


if __name__ == "__main__":
    main()
