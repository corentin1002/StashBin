# Reporting a security problem

**Please do not open a public issue.** Use [a private report](https://github.com/corentin1002/StashBin/security/advisories/new) instead: only the maintainer sees it. Say what you did, what happened, and the version (at the bottom of the About page, or `STASHBIN_VERSION` in `src/html.php`).

StashBin is maintained by one person in their own time. An answer can take a few days. You are credited in the release if you want to be.

## Which versions are fixed

The latest one. There are no older branches: a fix comes as a new release, described under **Security** in the [change log](CHANGELOG.md).

## If you run an instance

To hear about such a release: on the [project page](https://github.com/corentin1002/StashBin), **Watch → Custom → Releases**. Updating is [a few commands](DEPLOYMENT.md#updating).

## What is not a flaw

Some limits are known, and [written in the README](README.md#what-it-protects-from-and-what-it-does-not): above all, whoever controls the server can read what is created or opened from then on.
