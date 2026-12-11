# Project Notes

> Historical planning notes from the original DVSwitch Cockpit project. These describe the initial design, not the current release. See [README.md](../README.md) and [INSTALL.md](INSTALL.md) for current capabilities and installation instructions.

## Goal
Build a modern, browser-based DVSwitch dashboard beside the original installation without modifying the original DVSwitch files.

## Paths to preserve
- /usr/share/dvswitch
- /opt/Analog_Bridge

## New project path target
- /var/www/html/dvswitch_cockpit

## Scope reminder
This is not just a generic status page. It should be planned around the broader DVSwitch network model, including:
- BrandMeister (STFU path)
- TGIF
- YSF
- D-Star
- P25
- NXDN

## Current package note
This zip includes a runnable first-pass scaffold with mock-mode support and API wiring.
