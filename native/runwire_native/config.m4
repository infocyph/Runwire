PHP_ARG_ENABLE([runwire_native], [whether to enable Runwire native capabilities],
  [AS_HELP_STRING([--enable-runwire-native], [Enable optional Runwire native capabilities])], [no])

if test "$PHP_RUNWIRE_NATIVE" != "no"; then
  PHP_NEW_EXTENSION([runwire_native], [runwire_native.c], [$ext_shared])
fi
