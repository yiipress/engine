<p align="center">
    <a href="https://github.com/yiipress" target="_blank">
        <img src="./logo.svg" height="100px" alt="YiiPress">
    </a>
    <h1 align="center">YiiPress Static Website Engine</h1>
    <br>
</p>

[![Latest Stable Version](https://img.shields.io/github/v/release/yiipress/engine?sort=semver)](https://github.com/yiipress/engine/releases/latest)
[![Total Downloads](https://img.shields.io/github/downloads/yiipress/engine/total)](https://github.com/yiipress/engine/releases)
[![Tests](https://github.com/yiipress/engine/actions/workflows/run-tests.yml/badge.svg)](https://github.com/yiipress/engine/actions/workflows/run-tests.yml)
[![Static Analysis](https://github.com/yiipress/engine/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/yiipress/engine/actions/workflows/static-analysis.yml)
[![Coverage](https://codecov.io/github/yiipress/engine/graph/badge.svg)](https://codecov.io/github/yiipress/engine)
[![Mutation Tests](https://github.com/yiipress/engine/actions/workflows/mutation.yml/badge.svg)](https://github.com/yiipress/engine/actions/workflows/mutation.yml)
[![Mutation Score](https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fyiipress%2Fengine%2Fmaster)](https://dashboard.stryker-mutator.io/reports/github.com/yiipress/engine/master)
[![Workflow Security](https://github.com/yiipress/engine/actions/workflows/zizmor.yml/badge.svg)](https://github.com/yiipress/engine/actions/workflows/zizmor.yml)
[![Package](https://github.com/yiipress/engine/actions/workflows/package-static.yml/badge.svg)](https://github.com/yiipress/engine/actions/workflows/package-static.yml)

YiiPress is a fast, file-based static website engine powered by [Yii3](https://www.yiiframework.com/).
Write Markdown, build static HTML, and ship blogs, documentation, feeds, sitemaps, taxonomy pages, authors, search, redirects,
and assets without a database or any runtime.

## Install or update

Linux (x86-64) and macOS (Apple silicon):

```shell
curl -fsSL https://raw.githubusercontent.com/yiipress/engine/master/install.sh | sh
```

Windows (x86-64, PowerShell):

```powershell
irm https://raw.githubusercontent.com/yiipress/engine/master/install.ps1 | iex
```

Both installers verify the latest release checksum and put `yiipress` on `PATH`. Run the same command again to update it.
Set `YIIPRESS_INSTALL_DIR` to install into another directory.

Use the static binary for normal projects: it includes the runtime and native extensions, so you do not need Docker, PHP, Composer,
or a database on the machine that builds or previews the site.

## Features

- Static Linux, macOS, and Windows binaries for simple installs with no PHP runtime.
- Binary-only distroless Docker images for container-based workflows.
- Reusable GitHub Action for fast binary-based CI builds.
- Incremental and parallel builds with native Markdown, YAML, and syntax highlighting.
- Plain Markdown/YAML content that works well with Git.
- PHP templates for full control without learning a custom template language.
- Static production output that can be hosted anywhere.
- Markdown content with front matter, collections, standalone pages, taxonomies, authors, date archives, and summaries.
- Feeds, sitemap, canonical URLs, social meta tags, redirects, and static `404.html`.
- Native server-side syntax highlighting powered by Rust and syntect.
- Table of contents, Mermaid diagrams, video embeds, fuzzy search, asset fingerprinting, and Telegram import.
- Yii3-based preview routing, dependency injection, middleware, and PHP template support.

## Requirements

- For users: the `yiipress` static binary for your platform.
- For GitHub Actions: the YiiPress build action, which downloads the Linux binary automatically.
- For container workflows: Docker, using the published binary-only YiiPress image.
- For engine development from source: Docker and Docker Compose.

Source installs require PHP 8.5 and native extensions. Prefer the binary unless you are developing the engine itself.

## Installation

Use the installer for your platform at the beginning of this README. For unsupported architectures, download the static binary
from the latest GitHub release and put it in a directory included in `PATH` (`yiipress.exe` on Windows).

Create a content project:

```shell
mkdir mysite
cd mysite
```

Initialize content:

```shell
yiipress init:content
```

Start the development server:

```shell
yiipress serve
```

The preview server prints the URL it is listening on.

## General Usage

Configure the site in `content/config.yaml`:

```yaml
title: My Site
base_url: https://example.com
languages: [en]
permalink: /:collection/:slug/
taxonomies:
  - tags
  - categories
highlight_theme: "Solarized (dark)"
```

Create a collection in `content/blog/_collection.yaml`:

```yaml
title: Blog
sort_by: date
sort_direction: desc
feed: true
feed_limit: 20
listing: true
```

Write an entry in `content/blog/2026-01-15-hello-world.md`:

```markdown
---
title: Hello World
tags:
  - general
---

Welcome to my site.
```

Build the static site:

```shell
yiipress build
```

Generated files are written to `output/`.

Common commands:

```shell
yiipress new "My First Post" --collection=blog
yiipress build --workers=4
yiipress build --drafts --future
yiipress clean
```

Engine packaging commands, used by maintainers:

```shell
make package-phar
make package
make package-macos
make package-distroless
```

When using `serve`, HTML pages include live reload and a small edit button that opens the current Markdown source file in the
editor configured in `content/config.yaml`.

## Performance

### Standalone executables

The [StaticPHP 3 executables](docs/binaries-phar-docker.md#standalone-executable-sizes) measured **5.61–5.81 MiB**
across Linux, macOS, and Windows, including PHP and the native extensions.

On Linux x86-64, the standalone executable rebuilt the YiiPress documentation in **175 ms** and a site with
1,000 realistic entries in **1.194 s**. These are median times with two workers and caching disabled.
See the [comparison with StaticPHP 2](docs/benchmarking.md#standalone-build-times) for the hardware and method.

### Docker benchmarks

Benchmark highlights measured on 8 September 2026 in Docker on an AMD Ryzen 9 7950X, with PHP 8.5.10
and Xdebug disabled (five-iteration PHPBench modal estimates):

| Scenario | Mode | Time |
|---|---|---:|
| 10 000 entries across 3 collections | Full rebuild, 4 workers | ~2.16 s |
| 10 000 entries across 3 collections | Full rebuild, 8 workers | ~1.90 s |
| 10 000 entries across 3 collections | Incremental, no changes | ~254 ms |
| 10 000 entries across 3 collections | Incremental, 1 changed entry | ~910 ms |
| 1 000 realistic entries (~27 KB each) | Full rebuild, 4 workers | ~767 ms |
| 1 000 realistic entries (~27 KB each) | Incremental, no changes | ~93 ms |
| 1 000 realistic entries (~27 KB each) | Incremental, 1 changed entry | ~199 ms |

See [`docs/benchmarking.md`](docs/benchmarking.md#current-results-8-september-2026) for detailed results,
measurement conditions, and reproduction commands. Timings vary by hardware and filesystem.

## Documentation

Full documentation is available in [`docs/`](docs/) and at [yiipress.yiiframework.com](https://yiipress.yiiframework.com/).

- [Quickstart](docs/quickstart.md)
- [Content](docs/content.md)
- [Configuration](docs/configuration.md)
- [Importing content](docs/importing-content.md)
- [Commands](docs/commands.md)
- [GitHub Actions](docs/github-actions.md)
- [Templates](docs/templates.md)
- [Plugins](docs/plugins.md)
- [Deployment](docs/deployment.md)
- [Architecture](docs/architecture.md)
- [Engine](docs/engine.md)
- [Binaries, PHAR, Docker](docs/binaries-phar-docker.md)

## License

YiiPress Static Website Engine is free software. It is released under the terms of the BSD License.
Please see [`LICENSE.md`](./LICENSE.md) for more information.
