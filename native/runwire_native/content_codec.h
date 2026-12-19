#ifndef RUNWIRE_CONTENT_CODEC_H
#define RUNWIRE_CONTENT_CODEC_H

#if defined(HAVE_RUNWIRE_BROTLI) || defined(HAVE_RUNWIRE_ZSTD)

PHP_FUNCTION(runwire_native_codec_available);
PHP_FUNCTION(runwire_native_codec_open);
PHP_FUNCTION(runwire_native_codec_step);
PHP_MINIT_FUNCTION(runwire_native_codec);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_codec_available, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, coding, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_codec_open, 0, 2, IS_RESOURCE, 0)
    ZEND_ARG_TYPE_INFO(0, coding, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, encode, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_codec_step, 0, 4, IS_ARRAY, 0)
    ZEND_ARG_INFO(0, owner)
    ZEND_ARG_TYPE_INFO(0, input, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, maxOutputBytes, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, final, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

#define RUNWIRE_CODEC_FUNCTIONS \
    PHP_FE(runwire_native_codec_available, arginfo_codec_available) \
    PHP_FE(runwire_native_codec_open, arginfo_codec_open) \
    PHP_FE(runwire_native_codec_step, arginfo_codec_step)
#define RUNWIRE_CODEC_STARTUP PHP_MINIT(runwire_native_codec)

#else

#define RUNWIRE_CODEC_FUNCTIONS
#define RUNWIRE_CODEC_STARTUP NULL

#endif
#endif
