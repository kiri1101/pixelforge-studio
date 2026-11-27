# Laravel + Vue Starter Kit

## Introduction

Our Vue starter kit provides a robust, modern starting point for building Laravel applications with a Vue frontend using [Inertia](https://inertiajs.com).

Inertia allows you to build modern, single-page Vue applications using classic server-side routing and controllers. This lets you enjoy the frontend power of Vue combined with the incredible backend productivity of Laravel and lightning-fast Vite compilation.

This Vue starter kit utilizes Vue 3 and the Composition API, TypeScript, Tailwind, and the [shadcn-vue](https://www.shadcn-vue.com) component library.

## Official Documentation

Documentation for all Laravel starter kits can be found on the [Laravel website](https://laravel.com/docs/starter-kits).

## Make targets and Git Bash on Windows

`make check-pf-image` mounts `./docs` into the container with `-v "$(pwd)/docs:/var/www/html/docs"`. The Makefile sets `MSYS_NO_PATHCONV=1` itself (it is ignored outside MSYS), so every `make` target needs nothing extra.

Running the same `docker compose ... -v "$(pwd)/docs:/var/www/html/docs" ...` line directly in a Git Bash shell, outside `make`, needs `MSYS_NO_PATHCONV=1` in front of it. Without it, Git Bash rewrites the `/var/www/html/docs` part of the argument into a Windows path and the mount fails or lands in the wrong place.

```
MSYS_NO_PATHCONV=1 docker compose -f compose.dev.yml run --rm --build -e PIXELFORGE_FAKE=false -e PIXELFORGE_DEV_KEY -v "$(pwd)/docs:/var/www/html/docs" --entrypoint php app scripts/check-pf-image.php
```

## Contributing

Thank you for considering contributing to our starter kit! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

All contributions to the Starter Kits from now on should be made through [Maestro](https://github.com/laravel/maestro).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## License

The Laravel + Vue starter kit is open-sourced software licensed under the MIT license.
