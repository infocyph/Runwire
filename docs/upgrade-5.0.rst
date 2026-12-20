Runwire 5.0 migration
=====================

Inherited socket activation
---------------------------

Runwire 5.0 removes ``SocketActivation``, ``Runtime::listenActivated()`` and
the ``fromActivation()`` factories on the TCP, Unix and UDP listeners.
Register the existing server definition through ``Runtime::listen($server)``
or bind a standalone listener with its ``bind()`` factory.

Stop the service manager from pre-binding the endpoint before switching
to direct binding. Runwire then owns the listener and uses the configured
Unix path policy for a filesystem Unix socket. Keep explicit ``TlsOptions``
when binding HTTPS. Use :doc:`transport-guide-3.0` for configuration and
:doc:`production-operations-3.0` for startup and shutdown.

Composer installation
---------------------

Composer installs the PHP runtime and package metadata. The distribution
requires no build steps. Ordinary process I/O can use pipes or the caller's
existing terminal through ``IoMode::INHERIT``. A new controlling terminal with
resize still uses the optional host-installed native PTY capability described
in :doc:`process-supervision-4.1`.
