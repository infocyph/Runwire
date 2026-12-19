PHP_ARG_ENABLE([runwire_native], [whether to enable Runwire native capabilities],
  [AS_HELP_STRING([--enable-runwire-native], [Enable optional Runwire native capabilities])], [no])
PHP_ARG_WITH([runwire_brotli], [whether to include bounded Brotli coding],
  [AS_HELP_STRING([--with-runwire-brotli], [Link optional Brotli encoding and decoding])], [no], [no])
PHP_ARG_WITH([runwire_zstd], [whether to include bounded Zstandard coding],
  [AS_HELP_STRING([--with-runwire-zstd], [Link optional Zstandard encoding and decoding])], [no], [no])

if test "$PHP_RUNWIRE_NATIVE" != "no"; then
  if test "$PHP_RUNWIRE_BROTLI" != "no"; then
    PKG_CHECK_MODULES([RUNWIRE_BROTLI], [libbrotlienc >= 1.0.9 libbrotlidec >= 1.0.9])
    PHP_EVAL_INCLINE([$RUNWIRE_BROTLI_CFLAGS])
    PHP_EVAL_LIBLINE([$RUNWIRE_BROTLI_LIBS], [RUNWIRE_NATIVE_SHARED_LIBADD])
    AC_DEFINE([HAVE_RUNWIRE_BROTLI], [1], [Build bounded Brotli content coding])
  fi
  if test "$PHP_RUNWIRE_ZSTD" != "no"; then
    PKG_CHECK_MODULES([RUNWIRE_ZSTD], [libzstd >= 1.5.0])
    PHP_EVAL_INCLINE([$RUNWIRE_ZSTD_CFLAGS])
    PHP_EVAL_LIBLINE([$RUNWIRE_ZSTD_LIBS], [RUNWIRE_NATIVE_SHARED_LIBADD])
    AC_DEFINE([HAVE_RUNWIRE_ZSTD], [1], [Build bounded Zstandard content coding])
  fi
  PHP_SUBST([RUNWIRE_NATIVE_SHARED_LIBADD])
  PHP_NEW_EXTENSION([runwire_native], [runwire_native.c content_codec.c], [$ext_shared])
fi
