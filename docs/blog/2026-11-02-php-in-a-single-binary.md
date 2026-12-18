---
title: PHP in a single binary
summary: How to bundle a PHP command-line application with its runtime using PHAR and the micro SAPI.
draft: false
aliases:
  - /blog/how-it-works/
---

A PHAR archive can hold an entire PHP command-line application and its dependencies in one file.
Running the archive usually requires a separate PHP installation. Bundling the runtime with the archive
turns the two into a single executable.

## Building the executable

The build starts with two parts. The first is the PHAR, which includes a startup script called a *stub*.
The second is a PHP runtime built with the extensions the application needs.

[static-php-cli](https://static-php.dev/) builds that runtime as a file called `micro.sfx`.
It uses the [micro SAPI](https://micro.static-php.dev/en/index.html), which can read PHP code or a PHAR archive
appended to the executable. The `spc micro:combine` command joins the two files.

Here's how the pieces fit together for a Linux build.

```mermaid
flowchart TD
    accTitle: Building a standalone PHP executable
    accDescr: Application files become a PHAR archive. PHP and native extensions become micro.sfx. The two are combined into the executable.
    app["Application code, configuration and dependencies"] --> phar["app.phar"]
    php["PHP sources and selected native extensions"] --> spc["static-php-cli"]
    spc --> micro["micro.sfx"]
    phar --> combine["spc micro:combine"]
    micro --> combine
    combine --> executable["Standalone executable"]
    classDef input fill:#dbeafe,stroke:#2563eb,color:#172554
    classDef tool fill:#ede9fe,stroke:#7c3aed,color:#2e1065
    classDef output fill:#dcfce7,stroke:#15803d,color:#14532d
    class app,php input
    class spc,combine tool
    class phar,micro,executable output
```

## What happens at startup

When you launch the executable, the embedded PHP runtime runs the PHAR stub. The stub makes the files in the
archive available and loads the application's entry point. From there, the Zend Engine executes the PHP code
just as it would with a separate PHP installation.

## What still depends on the platform

The runtime and its native extensions are specific to an operating system and CPU architecture.
You can reuse the same PHAR across platforms if the application code is portable, but you need a matching
`micro.sfx` for each target.

When packaging an existing tool, check where it reads and writes files. For example, a template can live inside
the PHAR, while a cache needs a writable directory outside it. If the tool starts workers by invoking `php`,
that command may be missing on a machine where the packaged executable is the only PHP runtime.

For a concrete example, the YiiPress [engine documentation](../engine.md) describes the application,
[Binaries, PHAR, Docker](../binaries-phar-docker.md) covers the build process, and the
[Quickstart](../quickstart.md) shows how the packaged commands run.
