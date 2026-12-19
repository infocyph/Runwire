#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <signal.h>
#include <stdlib.h>
#include <sys/ioctl.h>
#include <sys/syscall.h>
#include <termios.h>
#include <unistd.h>

static ssize_t write_marker(char marker)
{
    ssize_t status;
    do {
        status = write(3, &marker, 1);
    } while (status < 0 && errno == EINTR);
    return status;
}

/* The parent verifies the one-byte readiness marker and FD 3 close on exec. */
static void fail(void)
{
    (void)write_marker('E');
    _exit(126);
}

static void reset_signals(void)
{
    sigset_t mask;
    struct sigaction action = {0};
    const int signals[] = {SIGINT, SIGQUIT, SIGHUP, SIGTERM, SIGTSTP, SIGTTIN, SIGTTOU, SIGWINCH};
    if (sigemptyset(&mask) != 0 || sigprocmask(SIG_SETMASK, &mask, NULL) != 0
        || sigemptyset(&action.sa_mask) != 0) {
        fail();
    }
    action.sa_handler = SIG_DFL;
    for (size_t i = 0; i < sizeof(signals) / sizeof(signals[0]); ++i) {
        if (sigaction(signals[i], &action, NULL) != 0) {
            fail();
        }
    }
}

int main(int argc, char **argv)
{
    reset_signals();
    if (argc < 2 || argv[1][0] != '/' || !isatty(0) || !isatty(1) || !isatty(2)
        || fcntl(3, F_SETFD, FD_CLOEXEC) != 0
        || setsid() < 0 || ioctl(0, TIOCSCTTY, 0) != 0
        || tcsetpgrp(0, getpid()) != 0) {
        fail();
    }
    /* No inherited unrelated socket, terminal master or worker descriptor crosses exec. */
#ifdef SYS_close_range
    if (syscall(SYS_close_range, 4U, ~0U, 0U) != 0) {
        fail();
    }
#else
    fail();
#endif
    if (write_marker('R') != 1) {
        fail();
    }
    execv(argv[1], argv + 1);
    fail();
}
