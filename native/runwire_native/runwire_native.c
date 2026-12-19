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
#include <netinet/in.h>
#include <stdbool.h>
#include <stdlib.h>
#include <string.h>
#include <sys/ioctl.h>
#include <sys/socket.h>
#include <termios.h>
#include <sys/stat.h>
#include <sys/un.h>
#include <unistd.h>

#define RW_MAX_ACTIVATION 256
#define RW_ACTIVATION_FIRST_FD 3

static bool activation_taken = false;

/* Parse canonical positive decimal environment values without overflow. */
static bool read_positive(const char *name, unsigned long max, unsigned long *result)
{
    const char *text = getenv(name);
    unsigned long value = 0;

    if (!text || *text < '1' || *text > '9') {
        return false;
    }
    for (; *text; ++text) {
        unsigned long digit;
        if (*text < '0' || *text > '9') {
            return false;
        }
        digit = (unsigned long)(*text - '0');
        if (digit > max || value > (max - digit) / 10) {
            return false;
        }
        value = value * 10 + digit;
    }
    *result = value;
    return true;
}

static bool socket_option(int fd, int option, int want)
{
    int value = 0;
    socklen_t size = sizeof(value);
    return getsockopt(fd, SOL_SOCKET, option, &value, &size) == 0
        && size == sizeof(value) && value == want;
}

/* The OpenSSL factory uses the public php_netstream_data_t prefix in the
 * supported PHP 8.4–8.6 ABI (its own stat and plain socket operations delegate
 * to php_stream_socket_ops). Never synthesize the private SSL state or install
 * SSL ops on an allocation made by a different factory. */
static bool tls_available(void)
{
#if defined(ZTS) || PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80700
    return false;
#else
    HashTable *transports = php_stream_xport_get_hash();
    void *tls = zend_hash_str_find_ptr(transports, "tls", sizeof("tls") - 1);
    return zend_hash_str_exists(&module_registry, "openssl", sizeof("openssl") - 1)
        && tls && tls == zend_hash_str_find_ptr(transports, "tcp", sizeof("tcp") - 1);
#endif
}

/* Allocate the native TCP/SSL transport without connecting or binding. */
static php_stream *activation_tls_stream(int fd)
{
    static const char endpoint[] = "tcp://127.0.0.1:0";
    php_stream *stream;
    php_netstream_data_t *socket;
    php_socket_t actual = 0;
    zend_string *error = NULL;

    if (!tls_available()) {
        return NULL;
    }
    stream = php_stream_xport_create(endpoint, sizeof(endpoint) - 1, 0,
        STREAM_XPORT_SERVER, NULL, NULL, NULL, &error, NULL);
    if (error) {
        zend_string_release(error);
    }
    if (!stream) {
        return NULL;
    }
    if (!stream->abstract || !stream->ops || !stream->ops->cast
        || strcmp(stream->ops->label, "tcp_socket/ssl") != 0
        || stream->ops->cast(stream, PHP_STREAM_AS_SOCKETD, (void **)&actual) != SUCCESS
        || actual != (php_socket_t)-1) {
        php_stream_close(stream);
        return NULL;
    }
    socket = (php_netstream_data_t *)stream->abstract;
    if (socket->socket != actual) {
        php_stream_close(stream);
        return NULL;
    }
    socket->socket = fd;
    if (stream->ops->cast(stream, PHP_STREAM_AS_SOCKETD, (void **)&actual) != SUCCESS || actual != fd) {
        socket->socket = -1;
        php_stream_close(stream);
        return NULL;
    }
    stream->flags |= PHP_STREAM_FLAG_NO_IO;
    return stream;
}

/* Validate the actual kernel address, protocol and listening/peer state. */
static bool match_socket(int fd, zend_string *spec)
{
    struct sockaddr_storage address = {0}, peer = {0};
    socklen_t size = sizeof(address), peer_size = sizeof(peer);
    const char *expected = ZSTR_VAL(spec);
    size_t length = ZSTR_LEN(spec);
    bool tcp, udp, local;
    zend_string *actual = NULL;
    bool matches;

    if (length <= 6 || length > 256 || memchr(expected, '\0', length)) {
        return false;
    }
    tcp = memcmp(expected, "tcp://", 6) == 0;
    if (memcmp(expected, "tls://", 6) == 0) {
        if (!tls_available()) {
            return false;
        }
        tcp = true;
    }
    udp = memcmp(expected, "udp://", 6) == 0;
    local = length > 7 && memcmp(expected, "unix://", 7) == 0;

    if ((!tcp && !udp && !local) || getsockname(fd, (struct sockaddr *)&address, &size) != 0) {
        return false;
    }
    if (local) {
        const struct sockaddr_un *unix_address = (const struct sockaddr_un *)&address;
        if (address.ss_family != AF_UNIX
            || size <= offsetof(struct sockaddr_un, sun_path)
            || unix_address->sun_path[0] != '/'
            || expected[7] != '/') {
            return false;
        }
    } else if (address.ss_family == AF_INET) {
        if (((struct sockaddr_in *)&address)->sin_port == 0) {
            return false;
        }
    } else if (address.ss_family == AF_INET6) {
        const struct sockaddr_in6 *ipv6 = (const struct sockaddr_in6 *)&address;
        if (ipv6->sin6_port == 0 || ipv6->sin6_scope_id != 0) {
            return false;
        }
    } else {
        return false;
    }
    if (!socket_option(fd, SO_TYPE, udp ? SOCK_DGRAM : SOCK_STREAM)
        || (!local && !socket_option(fd, SO_PROTOCOL, udp ? IPPROTO_UDP : IPPROTO_TCP))
        || !socket_option(fd, SO_ACCEPTCONN, udp ? 0 : 1)) {
        return false;
    }
    if (udp && (getpeername(fd, (struct sockaddr *)&peer, &peer_size) == 0 || errno != ENOTCONN)) {
        return false;
    }

    php_network_populate_name_from_sockaddr((struct sockaddr *)&address, size, &actual, NULL, NULL);
    if (!actual) {
        return false;
    }
    expected += local ? 7 : 6;
    length -= local ? 7 : 6;
    matches = ZSTR_LEN(actual) == length && memcmp(ZSTR_VAL(actual), expected, length) == 0;
    zend_string_release(actual);
    return matches;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_activation_take, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, expected, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

/* Explicit, all-at-once transfer: no descriptor is consumed until every one is validated. */
PHP_FUNCTION(runwire_native_activation_take)
{
    HashTable *expected;
    zval *spec;
    unsigned long pid, count;
    size_t index = 0;
    struct stat identities[RW_MAX_ACTIVATION];

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ARRAY_HT(expected)
    ZEND_PARSE_PARAMETERS_END();

#ifdef ZTS
    zend_throw_exception(spl_ce_RuntimeException, "Socket activation requires non-thread-safe CLI PHP.", 0);
    RETURN_THROWS();
#endif

    if (strcmp(sapi_module.name, "cli") != 0 || activation_taken
        || !read_positive("LISTEN_PID", INT_MAX, &pid) || pid != (unsigned long)getpid()
        || !read_positive("LISTEN_FDS", RW_MAX_ACTIVATION, &count)
        || count != zend_hash_num_elements(expected) || !zend_array_is_list(expected)) {
        zend_throw_exception(spl_ce_RuntimeException, "No matching unused CLI socket activation manifest.", 0);
        RETURN_THROWS();
    }

    ZEND_HASH_FOREACH_VAL(expected, spec) {
        int fd = RW_ACTIVATION_FIRST_FD + (int)index;
        if (Z_TYPE_P(spec) != IS_STRING || fstat(fd, &identities[index]) != 0
            || !S_ISSOCK(identities[index].st_mode) || !match_socket(fd, Z_STR_P(spec))) {
            zend_throw_exception(spl_ce_RuntimeException, "Inherited descriptor does not match its declared socket.", 0);
            RETURN_THROWS();
        }
        for (size_t previous = 0; previous < index; ++previous) {
            if (identities[previous].st_dev == identities[index].st_dev
                && identities[previous].st_ino == identities[index].st_ino) {
                zend_throw_exception(spl_ce_RuntimeException, "Duplicate inherited socket identity.", 0);
                RETURN_THROWS();
            }
        }
        ++index;
    } ZEND_HASH_FOREACH_END();

    /* Mark all originals close-on-exec before any ownership transfer. */
    for (index = 0; index < count; ++index) {
        int fd = RW_ACTIVATION_FIRST_FD + (int)index;
        int flags = fcntl(fd, F_GETFD);
        if (flags < 0 || fcntl(fd, F_SETFD, flags | FD_CLOEXEC) != 0) {
            zend_throw_exception(spl_ce_RuntimeException, "Unable to protect inherited descriptors from exec.", 0);
            RETURN_THROWS();
        }
    }

    /* A failed allocation retires only temporary duplicates, leaving protected originals untouched. */
    array_init_size(return_value, (uint32_t)count);
    index = 0;
    ZEND_HASH_FOREACH_VAL(expected, spec) {
        int fd = fcntl(RW_ACTIVATION_FIRST_FD + (int)index, F_DUPFD_CLOEXEC, RW_ACTIVATION_FIRST_FD);
        php_stream *stream;
        zval resource;
        if (fd < 0) {
            goto transfer_failed;
        }
        bool tls = memcmp(Z_STRVAL_P(spec), "tls://", 6) == 0;
        stream = tls ? activation_tls_stream(fd) : php_stream_sock_open_from_socket(fd, NULL);
        if (!stream) {
            close(fd);
            goto transfer_failed;
        }
        /* Same exported transport ops PHP itself uses for inherited socket streams. */
        if (!tls) {
            stream->ops = &php_stream_socket_ops;
        }
        php_stream_to_zval(stream, &resource);
        add_next_index_zval(return_value, &resource);
        ++index;
    } ZEND_HASH_FOREACH_END();

    activation_taken = true;
    for (index = 0; index < count; ++index) {
        close(RW_ACTIVATION_FIRST_FD + (int)index);
    }
    unsetenv("LISTEN_PID");
    unsetenv("LISTEN_FDS");
    unsetenv("LISTEN_FDNAMES");
    return;

transfer_failed:
    zval_ptr_dtor(return_value);
    ZVAL_UNDEF(return_value);
    zend_throw_exception(spl_ce_RuntimeException, "Unable to transfer inherited socket ownership.", 0);
    RETURN_THROWS();
}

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
    PHP_FE(runwire_native_activation_take, arginfo_activation_take)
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
