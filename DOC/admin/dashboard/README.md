# 365CMS Projektdokumentation | Admin: Dashboard

> **Stand:** 2026-12-29 | **Version:** 4.3.11 | **Status:** Stable

## English (summary)

This folder documents the admin start page `/admin` (sidebar entry *Dashboard*, a direct link at the top in both profiles). See [DASHBOARD.md](DASHBOARD.md).

## Deutsch

| Thema | Dokument |
|---|---|
| Aufbau, Widgets, Favoriten, Personalisierung, Datenquellen | [DASHBOARD.md](DASHBOARD.md) |
| Mitglieder-Dashboard (Frontend `/member`) | [../member/README.md](../member/README.md) |
| Navigation und Bereiche des Adminbereichs | [../README.md](../README.md) |

Nicht angemeldete Besucher werden von `/admin` auf die Loginseite (`/cms-login?redirect=…&login_error=session_required`) umgeleitet, angemeldete Nicht-Administratoren mit einer Weiterleitung direkt auf die Startseite des Mitgliederbereichs (`/member/dashboard`, bei abgeschaltetem Dashboard `/member/profile`).
