#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#if defined(HAVE_RUNWIRE_BROTLI) || defined(HAVE_RUNWIRE_ZSTD)

#include "php.h"
#include "ext/spl/spl_exceptions.h"
#include "Zend/zend_exceptions.h"
#include <stdbool.h>
#include <stdint.h>

#ifdef HAVE_RUNWIRE_BROTLI
# include <brotli/decode.h>
# include <brotli/encode.h>
# include <stddef.h>
# include <stdlib.h>
#endif

#ifdef HAVE_RUNWIRE_ZSTD
# include <zstd.h>
#endif

#define RW_CODEC_INPUT 4096
#define RW_CODEC_OUTPUT 16384
#define RW_BROTLI_HEAP_LIMIT (24u * 1024u * 1024u)

enum rw_coding { RW_NONE, RW_BROTLI, RW_ZSTD };

struct rw_codec {
    enum rw_coding coding;
    bool encode;
    bool ended;
    void *context;
#ifdef HAVE_RUNWIRE_BROTLI
    size_t allocated;
#endif
};

struct rw_codec_result {
    size_t consumed;
    size_t produced;
    bool boundary;
    bool more;
};

static int codec_resource_type;

#ifdef HAVE_RUNWIRE_BROTLI
/* The prefix retains alignment and lets free retire the exact native charge. */
union rw_codec_allocation {
    max_align_t alignment;
    size_t size;
};

static void *brotli_alloc(void *opaque, size_t size)
{
    struct rw_codec *owner = opaque;
    size_t charge;
    union rw_codec_allocation *allocation;

    if (size > RW_BROTLI_HEAP_LIMIT - sizeof(*allocation)) {
        return NULL;
    }
    charge = size + sizeof(*allocation);
    if (charge > RW_BROTLI_HEAP_LIMIT - owner->allocated) {
        return NULL;
    }
    allocation = malloc(charge);
    if (allocation == NULL) {
        return NULL;
    }
    allocation->size = charge;
    owner->allocated += charge;
    return allocation + 1;
}

static void brotli_free(void *opaque, void *address)
{
    struct rw_codec *owner = opaque;
    union rw_codec_allocation *allocation;

    if (address != NULL) {
        allocation = (union rw_codec_allocation *) address - 1;
        owner->allocated -= allocation->size;
        free(allocation);
    }
}

static bool brotli_open(struct rw_codec *owner)
{
    if (owner->encode) {
        BrotliEncoderState *state = BrotliEncoderCreateInstance(brotli_alloc, brotli_free, owner);
        owner->context = state;
        return state != NULL
            && BrotliEncoderSetParameter(state, BROTLI_PARAM_QUALITY, 4)
            && BrotliEncoderSetParameter(state, BROTLI_PARAM_LGWIN, 20);
    }
    owner->context = BrotliDecoderCreateInstance(brotli_alloc, brotli_free, owner);
    return owner->context != NULL;
}

static bool brotli_step(
    struct rw_codec *owner, const uint8_t *input, size_t length, uint8_t *output,
    size_t capacity, bool final, struct rw_codec_result *out
) {
    size_t remaining = length, available = capacity;

    if (owner->encode) {
        BrotliEncoderState *state = owner->context;
        if (!BrotliEncoderCompressStream(state, final ? BROTLI_OPERATION_FINISH : BROTLI_OPERATION_FLUSH,
                &remaining, &input, &available, &output, NULL)) {
            return false;
        }
        out->boundary = BrotliEncoderIsFinished(state);
        out->more = BrotliEncoderHasMoreOutput(state);
    } else {
        BrotliDecoderResult status = BrotliDecoderDecompressStream(owner->context, &remaining,
            &input, &available, &output, NULL);
        if (status == BROTLI_DECODER_RESULT_ERROR) {
            return false;
        }
        out->boundary = status == BROTLI_DECODER_RESULT_SUCCESS;
        out->more = status == BROTLI_DECODER_RESULT_NEEDS_MORE_OUTPUT;
    }

    out->consumed = length - remaining;
    out->produced = capacity - available;
    return true;
}
#endif

#ifdef HAVE_RUNWIRE_ZSTD
static bool zstd_open(struct rw_codec *owner)
{
    if (owner->encode) {
        ZSTD_CCtx *state = ZSTD_createCCtx();
        owner->context = state;
        return state != NULL
            && !ZSTD_isError(ZSTD_CCtx_setParameter(state, ZSTD_c_compressionLevel, 3))
            && !ZSTD_isError(ZSTD_CCtx_setParameter(state, ZSTD_c_windowLog, 20))
            && !ZSTD_isError(ZSTD_CCtx_setParameter(state, ZSTD_c_checksumFlag, 1));
    }
    ZSTD_DCtx *state = ZSTD_createDCtx();
    owner->context = state;
    /* RFC 9659 constrains HTTP zstd to an 8 MiB window. */
    return state != NULL && !ZSTD_isError(ZSTD_DCtx_setParameter(state, ZSTD_d_windowLogMax, 23));
}

static bool zstd_step(
    struct rw_codec *owner, const uint8_t *input, size_t length, uint8_t *output,
    size_t capacity, bool final, struct rw_codec_result *out
) {
    ZSTD_inBuffer in = {input, length, 0};
    ZSTD_outBuffer buffer = {output, capacity, 0};
    size_t status;

    if (owner->encode) {
        status = ZSTD_compressStream2(owner->context, &buffer, &in, final ? ZSTD_e_end : ZSTD_e_flush);
        out->boundary = final && status == 0;
        out->more = status != 0;
    } else {
        status = ZSTD_decompressStream(owner->context, &buffer, &in);
        out->boundary = status == 0;
        out->more = status != 0 && buffer.pos == buffer.size;
    }
    out->consumed = in.pos;
    out->produced = buffer.pos;
    return !ZSTD_isError(status);
}
#endif

static enum rw_coding codec_for(zend_string *coding)
{
#ifdef HAVE_RUNWIRE_BROTLI
    if (zend_string_equals_literal(coding, "br")) {
        return RW_BROTLI;
    }
#endif
#ifdef HAVE_RUNWIRE_ZSTD
    if (zend_string_equals_literal(coding, "zstd")) {
        return RW_ZSTD;
    }
#endif
    return RW_NONE;
}

static void codec_destroy(struct rw_codec *owner)
{
    if (owner->context != NULL) {
#ifdef HAVE_RUNWIRE_BROTLI
        if (owner->coding == RW_BROTLI) {
            if (owner->encode) {
                BrotliEncoderDestroyInstance(owner->context);
            } else {
                BrotliDecoderDestroyInstance(owner->context);
            }
        }
#endif
#ifdef HAVE_RUNWIRE_ZSTD
        if (owner->coding == RW_ZSTD) {
            if (owner->encode) {
                ZSTD_freeCCtx(owner->context);
            } else {
                ZSTD_freeDCtx(owner->context);
            }
        }
#endif
    }
    efree(owner);
}

static void codec_destruct(zend_resource *resource)
{
    codec_destroy(resource->ptr);
}

PHP_MINIT_FUNCTION(runwire_native_codec)
{
    codec_resource_type = zend_register_list_destructors_ex(codec_destruct, NULL, "Runwire content codec", module_number);
    return SUCCESS;
}

PHP_FUNCTION(runwire_native_codec_available)
{
    zend_string *coding;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(coding)
    ZEND_PARSE_PARAMETERS_END();
    RETURN_BOOL(codec_for(coding) != RW_NONE);
}

PHP_FUNCTION(runwire_native_codec_open)
{
    zend_string *coding;
    bool encode, opened = false;
    enum rw_coding kind;
    struct rw_codec *owner;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_STR(coding)
        Z_PARAM_BOOL(encode)
    ZEND_PARSE_PARAMETERS_END();
    kind = codec_for(coding);
    if (kind == RW_NONE) {
        zend_throw_exception(spl_ce_RuntimeException, "Requested native HTTP content coding is unavailable.", 0);
        RETURN_THROWS();
    }

    owner = ecalloc(1, sizeof(*owner));
    owner->coding = kind;
    owner->encode = encode;
#ifdef HAVE_RUNWIRE_BROTLI
    if (kind == RW_BROTLI) {
        opened = brotli_open(owner);
    }
#endif
#ifdef HAVE_RUNWIRE_ZSTD
    if (kind == RW_ZSTD) {
        opened = zstd_open(owner);
    }
#endif
    if (!opened) {
        codec_destroy(owner);
        zend_throw_exception(spl_ce_RuntimeException, "Cannot initialize native HTTP content coding.", 0);
        RETURN_THROWS();
    }
    RETURN_RES(zend_register_resource(owner, codec_resource_type));
}

PHP_FUNCTION(runwire_native_codec_step)
{
    zval *resource;
    zend_string *input, *output;
    zend_long maximum;
    bool final, success = false;
    struct rw_codec *owner;
    struct rw_codec_result result = {0};

    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_RESOURCE(resource)
        Z_PARAM_STR(input)
        Z_PARAM_LONG(maximum)
        Z_PARAM_BOOL(final)
    ZEND_PARSE_PARAMETERS_END();
    owner = zend_fetch_resource(Z_RES_P(resource), "Runwire content codec", codec_resource_type);
    if (owner == NULL) {
        RETURN_THROWS();
    }
    if (ZSTR_LEN(input) > RW_CODEC_INPUT || maximum < 1 || maximum > RW_CODEC_OUTPUT || owner->ended) {
        zend_throw_exception(spl_ce_RuntimeException, "Native HTTP codec step exceeds its bounds or has ended.", 0);
        RETURN_THROWS();
    }

    output = zend_string_alloc((size_t) maximum, 0);
#ifdef HAVE_RUNWIRE_BROTLI
    if (owner->coding == RW_BROTLI) {
        success = brotli_step(owner, (const uint8_t *) ZSTR_VAL(input), ZSTR_LEN(input),
            (uint8_t *) ZSTR_VAL(output), (size_t) maximum, final, &result);
        owner->ended = result.boundary || !success;
    }
#endif
#ifdef HAVE_RUNWIRE_ZSTD
    if (owner->coding == RW_ZSTD) {
        success = zstd_step(owner, (const uint8_t *) ZSTR_VAL(input), ZSTR_LEN(input),
            (uint8_t *) ZSTR_VAL(output), (size_t) maximum, final, &result);
        owner->ended = (owner->encode && result.boundary) || !success;
    }
#endif
    if (!success) {
        zend_string_release(output);
        zend_throw_exception(spl_ce_RuntimeException, "Native HTTP content coding failed.", 0);
        RETURN_THROWS();
    }

    ZSTR_LEN(output) = result.produced;
    ZSTR_VAL(output)[result.produced] = '\0';
    array_init_size(return_value, 4);
    add_next_index_str(return_value, output);
    add_next_index_long(return_value, (zend_long) result.consumed);
    add_next_index_bool(return_value, result.boundary);
    add_next_index_bool(return_value, result.more);
}
#endif
