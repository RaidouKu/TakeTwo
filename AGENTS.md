# Take Two Project Guide

Always use caveman mode. Use Ponytail for coding tasks.

## Identity and approved scope

**Development of a Web-Based Integrated Management System with 3D Shoe Customization and AI-Driven DSS for Take Two in Dasmariñas, Cavite.**

Take Two is a physical shoe-care store offering cleaning, deep cleaning, repair, recoloring, and its own care products. The user approved adapting the previous KickCraft system to this service workflow. Customers bring their own shoes. Do not represent service requests as purchases of new shoes.

## Main workflow

1. Guest chooses a shoe-care service.
2. Recolor customers optionally preview colors on the local original GLB sample.
3. Guest supplies name, email, phone, shoe details, number of pairs, and preferred drop-off date.
4. PHP validates and saves the request in MySQL before displaying a ticket.
5. Ticket appears onscreen; configured SMTP sends a copy to the booking email.
6. Customer tracks using ticket plus email, without an account.
7. Authenticated owner confirms drop-off, receives shoes, starts work, marks ready, and completes collection after checking the ticket.

Statuses: `pending`, `confirmed`, `received`, `in_progress`, `ready`, `completed`, `cancelled`. Do not skip service stages or reopen completed jobs. Drop-off dates are requests; staff confirm capacity, quote, and completion date. Never deduct old shoe inventory for service bookings.

## Architecture and current files

Keep Vue 3, existing Tailwind/UI controls, local Google `<model-viewer>`, PHP through XAMPP Apache, and MySQL. No Node application backend.

- Active entry: `src/main.js` → `src/TakeTwoApp.vue`.
- Visual system: `src/take-two.css`; booking rules: `src/take-two.js`.
- Local preview: `src/components/CareShoePreview.vue`, original `public/models/shoe-soleview-final.glb`. Preserve original mesh/material names. No downloaded branded replacements.
- Shared service catalog: `public/take-two-services.json`.
- Booking, tracking, queue, product shelf, SMTP, and optional Gemini: `api/care/`.
- Additive schema: `api/database/take-two.sql`. Never reimport baseline seeds into an existing database.
- SMTP dependency: `api/composer.json` and lock. Keep vendor ignored.
- Existing owner authentication is reused; management reads/updates require owner authorization.

Previous `src/App.vue`, admin/model tools, scanning, seller files, and old reservation endpoints remain preserved source. They are not the active customer flow. Preserve unrelated edits; do not delete old records or silently re-enable marketplace routes.

## Decision support

The user explicitly chose **both service recommendations and workload planning**. Questionnaires suggest available services. Staff planning uses aggregate active pair counts by service/date. Optional Gemini runs server-side on explicit actions using private credentials. Distinguish AI output from rule-based fallback. No contact details or free-text customer notes go to AI. Staff retain final judgment. Do not claim trained forecasting or completion predictions without historical duration/capacity data.

## Feature and validation limits

Owner manages an in-store care-product catalog. No fake live products/prices. Online payment, shipping, multi-store sellers, physical POS, and full inventory/accounting are outside the active workflow. Sample recolor geometry is a reference; staff assess actual shoes/materials. SMTP failure must not lose a saved booking or claim email success. Show clear loading, success, empty, and error states.

Validate fields on client and server. Use prepared statements, protected owner reads, guarded transitions, optimistic version checks, retry-safe creation, and no-cache responses. Secrets belong in ignored local config, never Vue or `VITE_*`.

## Checks

Read README, package.json, relevant source, and git status before edits. Add focused checks for non-trivial behavior. Run `npm test` (XAMPP PHP on PATH) and `npm run build` before committing. Full workflow: `php tools/test-take-two-workflow.php http://localhost:5174/api`, isolated `kickcraft_photo_scan_dev` only, Apache/MySQL running. Use test SMTP settings: fixture emails may be sent if configured. Never spend AI credits for routine checks.

Do not push, deploy, delete unrelated data, or rewrite Git history without explicit authorization.
