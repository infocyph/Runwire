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
    # Block before announcing readiness so a resize arriving just before a
    # blocking read stays pending for the synchronous wait.
    signal.pthread_sigmask(signal.SIG_BLOCK, {signal.SIGWINCH, signal.SIGINT})
    print("READY:" + dimensions(), flush=True)
    print("MERGED", file=sys.stderr, flush=True)
    resize = signal.sigtimedwait({signal.SIGWINCH}, 3.0)
    assert resize is not None and resize.si_signo == signal.SIGWINCH
    print("RESIZED:" + dimensions(), flush=True)
    print("INPUT:" + sys.stdin.readline().strip(), flush=True)
    interrupt = signal.sigtimedwait({signal.SIGINT}, 3.0)
    assert interrupt is not None and interrupt.si_signo == signal.SIGINT
    print("INTERRUPTED", flush=True)


if __name__ == "__main__":
    main()
