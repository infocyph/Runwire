Installation and first validation
=================================

Install Runwire
---------------

Runwire requires 64-bit PHP 8.4 or later and Composer. Install the package
version appropriate for your application:

.. code-block:: console

   composer require infocyph/runwire

The Composer distribution contains the PHP runtime and package metadata.
Installation does not require a C compiler or a Runwire native build.

To contribute to Runwire or run repository examples, clone the source and
install its development dependencies with ``composer install``.

Quick local inspection
----------------------

.. code-block:: console

   php -v
   php -m
   composer validate --strict

For a development checkout with dev dependencies installed:

.. code-block:: console

   composer install --no-interaction --prefer-dist --no-progress
   php tests/fixtures/portable_native_acceptance.php

The portable acceptance fixture checks real local HTTP, TCP,
Unix and UDP peer traffic. It does not require extra protocol extensions and
does not prove prefork capabilities or production performance.

Choose the relevant guides
--------------------------

* For runtime choice, ownership and lifecycle:
  :doc:`handbook-3.0` and :doc:`runtime-lifecycle-3.0`.
* For actual server/client configuration:
  :doc:`configuration-reference-3.0`.
* For HTTP/1.1, HTTP/2, WebSocket and outgoing TLS:
  :doc:`inbound-handbook-3.0` and :doc:`outbound-handbook-3.0`.
* For native worker orchestration:
  :doc:`supervision-handbook-3.0`.
* For deployment and host support:
  :doc:`production-operations-3.0` and :doc:`host-compatibility-3.0`.

Host and extension cautions
---------------------------

Portable Select, native prefork, FPM/FrankenPHP/RoadRunner and
Swoole/OpenSwoole host-owned runtimes have distinct ownership
contracts. Native prefork supervision requires appropriate PCNTL
and POSIX support. TLS requires OpenSSL. Explicit HTTP gzip and WebSocket
deflate require optional ext-zlib. Socket activation and native PTY require
an optional Linux native build, with PTY also requiring a trusted executable.
Native HTTP/3, QUIC and WebTransport remain excluded. Async file and
off-loop DNS workers require process execution capability.

See :doc:`features` for the complete feature/host inventory and
:doc:`security-handbook-3.0` before configuring untrusted endpoints.
