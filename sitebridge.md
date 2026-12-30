# SiteBridge project record

**Standalone version 4.1.0 · Private development**

The reusable plugin lives under [plugin](plugin/). The [Linux recovery kit](recovery/) is a separate package. See the [workflow guide](sitebridgeworkflow.md) and [build instructions](README.md). This repository contains no WordPress installation, site credentials, private plugin update worker or customer database.

## Current status

The standalone edition handles selected WordPress content and media, environment comparisons, GitHub App authorization, code review and push, staging checks, workflow generation, health checks and guarded rollback. It has been exercised with Twenty Twenty-Five without Elementor or WooCommerce. App creation and staging delivery were verified using a separate private integration site. Workflow proposals, promotion and reversal used simulated GitHub responses. An end-to-end clean installation of the generic receiver and production promotion still need verification.

Open work includes initial migration, simpler hosting setup, true pull with conflict resolution, automated integration tests across supported PHP and database versions, failure rehearsals and WordPress.org review. The ZIP download does not modify local code. Arbitrary database changes, live orders and credentials are outside content synchronization.

## Release history

### Unreleased · 2026-12-30

- Established the independent source repository, release tags, separate ZIP builds and read-only CI checks. No plugin runtime change or new release.
- Imported the seven archived standalone releases as sequential source snapshots. Tag dates reflect import time. PHP was preserved. A site-specific installation note in the first four readmes was generalized. Both 4.x snapshots include the corresponding Linux kit. Private helper packages are excluded.
- Verified every tagged PHP file against the archived source. Both rebuilt 4.1.0 packages matched the original file contents. Tested the rebuilt plugin in isolated WordPress with simulated GitHub registration, staging, rollback, stale requests and production gates.
- The first four snapshots used an earlier loader and readme naming convention. Use the current loader for a fresh install. Review upgrade paths for older activated plugin filenames. Keep a backup before replacing an installation.

### 4.1.0 · v4.1.0

Guided workflow previews and optional setup branch, clearer deployment dashboard, rollback navigation and ZIP downloads. Default deployments do not require workflow-writing access.

### 4.0.0 · v4.0.0

Private GitHub Apps, repository selection, short-lived installation tokens, reviewed code commits, workflow status, production promotion checks and guarded code reversal. Separated the generic recovery kit and private integrations.

### 3.0.0 · v3.0.0

Introduced support for deployment helper integration. Historical source for review only. No private worker or server credentials are included.

### 2.0.0 · v2.0.0

Added environment comparison, deployment ordering, update checks and recovery safeguards.

### 1.2.0 · v1.2.0

Separated local changes, submitted content and destination status.

### 1.1.0 · v1.1.0

Added selection in batches of 20 and up to 10 MiB of new media.

### 1.0.0 · v1.0.0

Initial signed content transfer, receiver review, diagnostics, recovery and signed release files.

## Maintaining this record

Add a dated entry with the reason, version, changed behavior, affected packages, setup and permission changes, tests, recovery instructions and remaining risks for each upgrade. Keep historical entries. Distinguish simulated tests from deployments. Update the workflow guide for user-facing changes.
