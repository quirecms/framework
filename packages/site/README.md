# Quire Site

What a [Quire](https://quirecms.com) site runs on: PHP, Symfony and the other packages Quire is tested with.

A site's `composer.json` requires this package and Quire's own, and nothing Quire uses beside them. So updating Quire is all there is to do: a Quire that runs on a newer Symfony brings it. It has no code of its own.

- **Symfony stays on the minor version this Quire is tested with,** every package of it. The next minor version comes with a Quire release.
- **Fixes come as they are released:** any newer patch version is allowed, and versions with known security flaws are refused (by `quire/core`).
- **What a site adds is its own:** packages it requires itself stay in its `composer.json`.

An application that Quire is one part of requires `quire/core` instead, and chooses its own versions.

License: MIT.
