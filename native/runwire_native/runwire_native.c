#ifndef _GNU_SOURCE
# define _GNU_SOURCE
#endif

#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#include "php.h"
#include "php_network.h"
#include "SAPI.h"
#include "ext/spl/spl_exceptions.h"
#include "Zend/zend_exceptions.h"
#include "content_codec.h"

#if !defined(__linux__)
# error "Runwire native capabilities currently require Linux"
#endif

#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <stdbool.h>
#include <stdlib.h>
#include <string.h>
#include <sys/ioctl.h>
#include <termios.h>
#include <unistd.h>

/* PTY operations only accept genuine Linux Unix98 master descriptors. */
static bool pty_allowed(void)
{
#ifdef ZTS
    return false;
#else
    return strcmp(sapi_module.name, "cli") == 0;
#endif
}

static int pty_master_fd(zval *resource)
{
    php_stream *stream;
    php_socket_t fd;
    unsigned int number;
    php_stream_from_zval_no_verify(stream, resource);
    if (!pty_allowed() || !stream
        || php_stream_cast(stream, PHP_STREAM_AS_FD | PHP_STREAM_CAST_INTERNAL, (void **)&fd, 0) != SUCCESS
        || (fcntl(fd, F_GETFL) & O_NONBLOCK) == 0
        || ioctl(fd, TIOCGPTN, &number) != 0) {
        zend_throw_exception(spl_ce_RuntimeException, "Invalid native PTY master capability.", 0);
        return -1;
    }
    return fd;
}

static bool pty_size(int fd, zend_long rows, zend_long columns)
{
    struct winsize size = {0};
    if (rows < 1 || rows > USHRT_MAX || columns < 1 || columns > USHRT_MAX) {
        return false;
    }
    size.ws_row = (unsigned short)rows;
    size.ws_col = (unsigned short)columns;
    return ioctl(fd, TIOCSWINSZ, &size) == 0;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pty_open, 0, 2, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, rows, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, columns, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(runwire_native_pty_open)
{
    zend_long rows, columns;
    int fds[3] = {-1, -1, -1};
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(rows)
        Z_PARAM_LONG(columns)
    ZEND_PARSE_PARAMETERS_END();

    if (!pty_allowed()) {
        zend_throw_exception(spl_ce_RuntimeException, "PTY requires non-thread-safe Linux CLI PHP.", 0);
        RETURN_THROWS();
    }
    fds[1] = posix_openpt(O_RDWR | O_NOCTTY | O_CLOEXEC | O_NONBLOCK);
    if (fds[1] < 0 || grantpt(fds[1]) != 0 || unlockpt(fds[1]) != 0
        || !pty_size(fds[1], rows, columns)) {
        goto failed;
    }
    fds[2] = ioctl(fds[1], TIOCGPTPEER, O_RDWR | O_NOCTTY | O_CLOEXEC);
    fds[0] = fcntl(fds[1], F_DUPFD_CLOEXEC, 3);
    if (fds[0] < 0 || fds[2] < 0) {
        goto failed;
    }
    array_init_size(return_value, 3);
    for (size_t index = 0; index < 3; ++index) {
        php_stream *stream = php_stream_fopen_from_fd(fds[index], "r+b", NULL);
        zval resource;
        if (!stream) {
            zval_ptr_dtor(return_value);
            ZVAL_UNDEF(return_value);
            goto failed;
        }
        fds[index] = -1;
        stream->flags |= PHP_STREAM_FLAG_NO_SEEK;
        php_stream_to_zval(stream, &resource);
        add_next_index_zval(return_value, &resource);
    }
    return;

failed:
    for (size_t index = 0; index < 3; ++index) {
        if (fds[index] >= 0) {
            close(fds[index]);
        }
    }
    zend_throw_exception(spl_ce_RuntimeException, "Unable to allocate a protected native PTY.", 0);
    RETURN_THROWS();
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pty_read, 0, 2, IS_STRING, 1)
    ZEND_ARG_INFO(0, master)
    ZEND_ARG_TYPE_INFO(0, bytes, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(runwire_native_pty_read)
{
    zval *resource;
    zend_long bytes;
    int fd, error;
    ssize_t count;
    zend_string *buffer;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_LONG(bytes)
    ZEND_PARSE_PARAMETERS_END();
    fd = pty_master_fd(resource);
    if (fd < 0) {
        RETURN_THROWS();
    }
    if (bytes < 1 || bytes > 65536) {
        zend_throw_exception(spl_ce_RuntimeException, "Invalid PTY read byte budget.", 0);
        RETURN_THROWS();
    }
    buffer = zend_string_alloc((size_t)bytes, 0);
    count = read(fd, ZSTR_VAL(buffer), (size_t)bytes);
    if (count > 0) {
        ZSTR_LEN(buffer) = (size_t)count;
        ZSTR_VAL(buffer)[count] = '\0';
        RETURN_STR(buffer);
    }
    error = errno;
    zend_string_release(buffer);
    if (count == 0 || error == EIO) {
        RETURN_NULL();
    }
    if (error == EAGAIN || error == EINTR) {
        RETURN_EMPTY_STRING();
    }
    zend_throw_exception(spl_ce_RuntimeException, "Native PTY read failed.", 0);
    RETURN_THROWS();
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pty_write, 0, 2, IS_LONG, 1)
    ZEND_ARG_INFO(0, master)
    ZEND_ARG_TYPE_INFO(0, bytes, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(runwire_native_pty_write)
{
    zval *resource;
    zend_string *bytes;
    int fd;
    ssize_t count;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_STR(bytes)
    ZEND_PARSE_PARAMETERS_END();
    fd = pty_master_fd(resource);
    if (fd < 0) {
        RETURN_THROWS();
    }
    if (ZSTR_LEN(bytes) > 65536) {
        zend_throw_exception(spl_ce_RuntimeException, "Invalid PTY write byte budget.", 0);
        RETURN_THROWS();
    }
    count = write(fd, ZSTR_VAL(bytes), ZSTR_LEN(bytes));
    if (count >= 0) {
        RETURN_LONG(count);
    }
    if (errno == EIO) {
        RETURN_NULL();
    }
    if (errno == EAGAIN || errno == EINTR) {
        RETURN_LONG(0);
    }
    zend_throw_exception(spl_ce_RuntimeException, "Native PTY write failed.", 0);
    RETURN_THROWS();
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pty_resize, 0, 3, IS_VOID, 0)
    ZEND_ARG_INFO(0, master)
    ZEND_ARG_TYPE_INFO(0, rows, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, columns, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(runwire_native_pty_resize)
{
    zval *resource;
    zend_long rows, columns;
    int fd;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_LONG(rows)
        Z_PARAM_LONG(columns)
    ZEND_PARSE_PARAMETERS_END();
    fd = pty_master_fd(resource);
    if (fd < 0) {
        RETURN_THROWS();
    }
    if (!pty_size(fd, rows, columns)) {
        zend_throw_exception(spl_ce_RuntimeException, "Native PTY resize failed.", 0);
        RETURN_THROWS();
    }
}

static const zend_function_entry runwire_native_functions[] = {
    PHP_FE(runwire_native_pty_open, arginfo_pty_open)
    PHP_FE(runwire_native_pty_read, arginfo_pty_read)
    PHP_FE(runwire_native_pty_write, arginfo_pty_write)
    PHP_FE(runwire_native_pty_resize, arginfo_pty_resize)
    RUNWIRE_CODEC_FUNCTIONS
    PHP_FE_END
};

zend_module_entry runwire_native_module_entry = {
    STANDARD_MODULE_HEADER,
    "runwire_native",
    runwire_native_functions,
    RUNWIRE_CODEC_STARTUP, NULL, NULL, NULL, NULL,
    "0.2.0",
    STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_RUNWIRE_NATIVE
ZEND_GET_MODULE(runwire_native)
#endif
