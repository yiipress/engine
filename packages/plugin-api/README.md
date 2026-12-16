# YiiPress plugin API

This Composer library supplies the interfaces for content processors and the models they receive.
It requires PHP 8.5 and mbstring. A processor can use it without installing the engine or its
native Markdown and syntax highlighting extensions.

| Interface in `YiiPress\Processor` | Purpose |
| --- | --- |
| `ContentProcessorInterface` | Transform content for an entry |
| `AssetProcessorInterface` | Supply head markup and asset files |
| `RootPathAwareProcessorInterface` | Receive the current root path |
| `SiteConfigAwareProcessorInterface` | Receive the site configuration |

## Develop a processor locally

The package lives in the engine repository. For a processor project next to an engine checkout,
add this to the processor's `composer.json` and run `composer install`.

```json
{
    "repositories": [
        {"type": "path", "url": "../engine/packages/plugin-api"}
    ],
    "require": {
        "yiipress/plugin-api": "*@dev"
    }
}
```

```php
<?php

use YiiPress\Content\Model\Entry;
use YiiPress\Processor\ContentProcessorInterface;

final class TitleProcessor implements ContentProcessorInterface
{
    public function process(string $content, Entry $entry): string
    {
        return str_replace('[title]', $entry->title, $content);
    }
}
```

YiiPress supplies these classes at runtime. Keep the original namespaces and avoid shipping a
second copy of the API with a processor. The engine pins the local development line in its
Composer path repository. An independent release can be versioned from this directory.
