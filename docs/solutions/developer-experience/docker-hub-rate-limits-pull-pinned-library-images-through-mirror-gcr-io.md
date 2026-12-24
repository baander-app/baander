---
title: When Docker Hub rate-limits a local build or preview, pull the pinned library images through mirror.gcr.io
date: 2026-12-14
last_updated: 2026-12-24
category: developer-experience
module: Local image builds and the preview's release preparation (docker buildx, make preview-up, ToolingConfiguration image roles)
problem_type: developer_experience
component: development_workflow
related_components: [tooling]
severity: medium
applies_when:
  - "A local docker buildx build or make preview-up fails with \"429 Too Many Requests\" and \"toomanyrequests: You have reached your unauthenticated pull rate limit\""
  - A Dockerfile or an image role names a Docker Hub library image pinned by digest
  - Several agents or worktrees build images and start previews on one host in a short time
tags: [docker-hub, rate-limit, toomanyrequests, mirror-gcr-io, buildx, build-context, preview-up, image-roles, digest-pin]
---

# When Docker Hub rate-limits a local build or preview, pull the pinned library images through mirror.gcr.io

## Context

On 2026-12-14 several worktrees on one host built images and started previews within
a few hours. Docker Hub then refused anonymous pulls with `429 Too Many Requests` and
`toomanyrequests: You have reached your unauthenticated pull rate limit`. The refused
references were Docker Hub library images pinned by digest:

- `nginx:stable-alpine@sha256:f0727776…` and `redis:7-alpine@sha256:7f7d30b7…`, the
  defaults of the `nginx` and `developmentRedis` image roles in
  `packages/baander-configuration/resources/tooling-defaults.json`;
- `nginx:alpine@sha256:25a0ee12…`, the `FROM` of `docker/nginx/Dockerfile`;
- `buildpack-deps:trixie@sha256:…`, the `FROM` of the `base-builder` stage in
  `docker/ffmpeg/Dockerfile`.

Two first attempts failed:

- **A local copy did not help the preview.** `ReleaseBuilder::prepare()`
  (`packages/baander-dev-environment/src/Release/ReleaseBuilder.php`) ran
  `docker pull <reference>` for the `nginx` role on every release it prepared, also when
  the daemon held that digest. Since 2026-12-24, after a refused pull stopped an update of
  `baander.test`, it pulls a reference with a digest only when the daemon does not hold it.
  A reference without a digest is still pulled every time. A copy that came from the mirror
  carries the mirror's name, so it does not count as the Docker Hub reference.
- **A `--build-context` keyed by the bare image name is ignored.** BuildKit matched a
  named context to a `FROM` only when the key equalled the whole `FROM` string, digest
  included.
  `nginx:alpine=docker-image://…` leaves `FROM nginx:alpine@sha256:25a0…` pulling from
  Docker Hub.

## Guidance

`mirror.gcr.io` serves Docker Hub's library images under the same digests. A
reference pinned by digest names the same content whichever registry serves it, so
pull the identical digest from the mirror.

**For a `docker buildx build`,** map each refused `FROM` string to the mirror with a
named build context whose key is the whole `FROM` string:

```sh
D=sha256:25a0ee122bb000ec1286aa01f6dd34c8e01fb1a2c730e723398c513093cdc2c8
DOCKER_CONTEXT=default docker buildx build --load \
  --build-context "nginx:alpine@$D=docker-image://mirror.gcr.io/library/nginx@$D" \
  -f docker/nginx/Dockerfile -t baander-nginx:local docker
```

The Dockerfile stays unchanged; the override lives only on the command line.

**For `make preview-up`,** set the image role's environment override to the mirror
reference with the same digest. `ToolingConfiguration`
(`packages/baander-configuration/src/ToolingConfiguration.php`) replaces the role's
whole `reference` with the variable's value, and the
[workflow tooling page](../../../docs-book/part-2-developer-guide/getting-started/workflow-tooling.md)
lists every role and its variable:

```sh
BAANDER_NGINX_IMAGE=mirror.gcr.io/library/nginx:stable-alpine@sha256:83cc137be6094da4a311e2882a048eb15d463ff06250f4c05dd611d27468bdce \
BAANDER_DEVELOPMENT_REDIS_IMAGE=mirror.gcr.io/library/redis:7-alpine@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe \
DOCKER_CONTEXT=default make preview-up OPTIONS="--docker-context default"
```

Copy the digest from `tooling-defaults.json` or the `FROM` line; never drop it. The
`ffmpeg` role already pulls from GHCR, and the `postgres` role builds from
`docker/postgres/Dockerfile` by default, so neither needs the mirror.

## Why This Matters

The image builds resolve their base images on every run, so the limit stops every agent on
the host at once, and waiting for the window to reset costs hours. The mirror keeps
the pinned content: the digest is the same, so the preview runs exactly the images
the catalog names, and nothing in the tree changes. An override that dropped the
digest, or that pointed at a different tag, would silently swap the image under test.

## When to Apply

- Use the mirror only for Docker Hub references pinned by digest. A tag without a
  digest can resolve to different content on the mirror.
- This session verified the mirror for the `library/nginx`, `library/redis` and
  `library/buildpack-deps` digests above. Other Docker Hub repositories, such as
  `axllent/mailpit` (the `mailpit` role), were not tried.
- The overrides are per command. Do not commit a mirror reference into
  `tooling-defaults.json` or a Dockerfile: the mirror works around one host's limit
  and changes no pin.
- CI on GitHub pulls the drills' Docker Hub images from its own GHCR copies at the
  same digests. It sets the same overrides per job, plus a build context keyed by the
  whole `FROM` image reference for each of the proxy drill's two bases, and commits no
  mirror reference either. The [CI guide](../../../docs-book/part-2-developer-guide/contributing/continuous-integration.md#drill-images-from-docker-hub)
  describes the copies.

## Examples

The refused pull, as `make preview-up` reported it:

```text
429 Too Many Requests
toomanyrequests: You have reached your unauthenticated pull rate limit. Sign in for a higher limit: https://www.docker.com/increase-rate-limit
```

A build context keyed by the image name without its digest
(`nginx:alpine3.24=docker-image://mirror.gcr.io/library/nginx@sha256:25a0…`, for
`docker/nginx/Dockerfile.test`) left the `FROM` on Docker Hub:

```text
ERROR: failed to build: failed to solve: nginx:alpine3.24@sha256:25a0ee122bb000ec1286aa01f6dd34c8e01fb1a2c730e723398c513093cdc2c8: failed to resolve source metadata for docker.io/library/nginx:alpine3.24@sha256:25a0ee122bb000ec1286aa01f6dd34c8e01fb1a2c730e723398c513093cdc2c8: unexpected status from HEAD request to https://registry-1.docker.io/v2/library/nginx/manifests/sha256:25a0ee122bb000ec1286aa01f6dd34c8e01fb1a2c730e723398c513093cdc2c8: 429 Too Many Requests
```

Keyed by the full `FROM` string (`nginx:alpine3.24@sha256:25a0…`), the same build
pulled from the mirror. A preview started with the two overrides from Guidance
reported `Ready`, and the admin browser spec ran against it.

## Related

- [Rebuild the local CI image and run WebKit harnesses in the Playwright image](local-gate-images-and-webkit-harness-runs.md):
  `make preview-up` failing with "No such image", a missing local image rather than a
  refused pull.
- [Development environment](../../../docs-book/part-2-developer-guide/getting-started/development-environment.md):
  the preview lifecycle, and `BAANDER_FFMPEG_IMAGE` for a host that cannot pull the
  GHCR FFmpeg image.
