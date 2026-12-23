---
title: GHCR denies a write right after a push has created the package, so a first publication needs a rerun per new image
date: "2026-12-23"
category: developer-experience
module: Image publication (.github/workflows/ci.yaml, build-and-push)
problem_type: developer_experience
component: development_workflow
related_components: [tooling]
severity: low
applies_when:
  - "A publishing job on GitHub ends with \"error from registry: denied\" after its layers read \"Pushed\""
  - The image it pushes has no package on GHCR yet
  - A workflow is about to publish an image under a new name
tags: [ghcr, registry-denied, docker-push, package-creation, publication, github-actions]
---

# GHCR denies a write right after a push has created the package, so a first publication needs a rerun per new image

## Context

`build-and-push` publishes three images. On 2026-12-23 it published
`ghcr.io/baander-app/baander-worker` and `baander-operator` for the first time, and run
51345125417 needed three attempts:

| Attempt | Failing push | What the attempt left behind |
|---------|--------------|------------------------------|
| 1 | `baander-worker`, amd64 | the `baander-worker` package |
| 2 | `baander-operator`, amd64 | the `baander-operator` package |
| 3 | none | all tags |

Each failing log ends the same way: some layers read `Pushed`, then
`error from registry: denied`. A rerun uses the same workflow file, so the job's
permissions and its login were the same in all three attempts.

## Guidance

Rerun the failed job, once per image that has no package yet. The layers that were pushed
read `Layer already exists` in the next attempt, so a rerun costs little.

Do not change the token, the permissions or the login before that rerun. A missing
permission would stop the rerun at the same image; here each rerun got past the image
that had failed.

A workflow that publishes a new image name has this failure on its first run. After the
first successful run, check the package's visibility: a runner that pulls the image
without logging in needs it public (`docs-book/part-2-developer-guide/contributing/continuous-integration.md`).

## Why This Matters

The message reads like a permission problem, and the job runs at the end of a pipeline
that takes hours. Whoever reads it that way changes permissions and then sees the next run
pass, because the package exists by then and not because of the change.

## When to Apply

Only for a package that does not exist yet. The cause inside GHCR was not established: the
evidence is the order of the attempts above, in which each denied push belonged to the
package it had just created.
