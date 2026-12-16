#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#include "php.h"
#include "php_network.h"
#include "SAPI.h"
#include "ext/spl/spl_exceptions.h"
#include "Zend/zend_exceptions.h"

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
#include <sys/socket.h>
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
    for (index = 0; index < count; ++index) {
        int fd = fcntl(RW_ACTIVATION_FIRST_FD + (int)index, F_DUPFD_CLOEXEC, RW_ACTIVATION_FIRST_FD);
        php_stream *stream;
        zval resource;
        if (fd < 0) {
            goto transfer_failed;
        }
        stream = php_stream_sock_open_from_socket(fd, NULL);
        if (!stream) {
            close(fd);
            goto transfer_failed;
        }
        /* Same exported transport ops PHP itself uses for inherited socket streams. */
        stream->ops = &php_stream_socket_ops;
        php_stream_to_zval(stream, &resource);
        add_next_index_zval(return_value, &resource);
    }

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

static const zend_function_entry runwire_native_functions[] = {
    PHP_FE(runwire_native_activation_take, arginfo_activation_take)
    PHP_FE_END
};

zend_module_entry runwire_native_module_entry = {
    STANDARD_MODULE_HEADER,
    "runwire_native",
    runwire_native_functions,
    NULL, NULL, NULL, NULL, NULL,
    "0.1.0",
    STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_RUNWIRE_NATIVE
ZEND_GET_MODULE(runwire_native)
#endif
