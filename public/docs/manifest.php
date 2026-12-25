<?php
return json_decode(<<<'JSON'
{
  "categories": [
    {
      "id": "start",
      "title": "Start here",
      "icon": "rocket_launch",
      "topics": [
        "getting-started",
        "roles-permissions"
      ]
    },
    {
      "id": "operations",
      "title": "Members & operations",
      "icon": "groups",
      "topics": [
        "members-admissions",
        "plans-fees",
        "attendance-kiosk",
        "belt-exams",
        "classes-schedule",
        "crm-enquiries",
        "member-portal"
      ]
    },
    {
      "id": "money",
      "title": "Payments & finance",
      "icon": "payments",
      "topics": [
        "payments-verification",
        "finance-ledger"
      ]
    },
    {
      "id": "admin",
      "title": "Administration",
      "icon": "admin_panel_settings",
      "topics": [
        "staff-branches",
        "communication",
        "notifications",
        "id-cards",
        "reports-audit"
      ]
    },
    {
      "id": "config",
      "title": "Configuration",
      "icon": "tune",
      "topics": [
        "branding",
        "banner-gallery",
        "smtp-email"
      ]
    },
    {
      "id": "reference",
      "title": "Data & help",
      "icon": "menu_book",
      "topics": [
        "data-export-backup",
        "security-privacy",
        "troubleshooting"
      ]
    },
    {
      "id": "deployment",
      "title": "Deployment & tenancy",
      "icon": "dns",
      "topics": [
        "installation-wizard",
        "multi-tenant-domains",
        "demo-data-management",
        "module-access"
      ]
    }
  ],
  "topics": {
    "getting-started": {
      "title": "Getting started",
      "category": "start",
      "icon": "rocket_launch",
      "summary": "Sign in, change your password, find your way around and run OxyFit locally.",
      "file": "getting-started.md",
      "categoryTitle": "Start here"
    },
    "roles-permissions": {
      "title": "Roles & permissions",
      "category": "start",
      "icon": "badge",
      "summary": "Understand what each role can see and how RBAC Policy controls access.",
      "file": "roles-permissions.md",
      "categoryTitle": "Start here"
    },
    "members-admissions": {
      "title": "Members & admissions",
      "category": "operations",
      "icon": "person_add",
      "summary": "Register members, approve online applications, import and export the directory.",
      "file": "members-admissions.md",
      "categoryTitle": "Members & operations"
    },
    "plans-fees": {
      "title": "Plans, levels & fees",
      "category": "operations",
      "icon": "sell",
      "summary": "Set membership plans, levels, custom fees and business terminology.",
      "file": "plans-fees.md",
      "categoryTitle": "Members & operations"
    },
    "payments-verification": {
      "title": "Payments & verification",
      "category": "money",
      "icon": "verified",
      "summary": "UPI, bank transfer, gateway payments, partial payments and approval rules.",
      "file": "payments-verification.md",
      "categoryTitle": "Payments & finance"
    },
    "attendance-kiosk": {
      "title": "Attendance & QR check-in",
      "category": "operations",
      "icon": "qr_code_scanner",
      "summary": "Mark daily attendance, use the QR kiosk and review holidays and history.",
      "file": "attendance-kiosk.md",
      "categoryTitle": "Members & operations"
    },
    "belt-exams": {
      "title": "Belt exams & applications",
      "category": "operations",
      "icon": "sports_martial_arts",
      "summary": "Configure levels, open the belt exam portal and manage candidate applications.",
      "file": "belt-exams.md",
      "categoryTitle": "Members & operations"
    },
    "classes-schedule": {
      "title": "Classes & schedules",
      "category": "operations",
      "icon": "calendar_month",
      "summary": "Plan training sessions, assign instructors and view schedules by branch.",
      "file": "classes-schedule.md",
      "categoryTitle": "Members & operations"
    },
    "crm-enquiries": {
      "title": "Enquiries & CRM",
      "category": "operations",
      "icon": "handshake",
      "summary": "Capture leads, schedule follow-ups and convert enquiries into admissions.",
      "file": "crm-enquiries.md",
      "categoryTitle": "Members & operations"
    },
    "member-portal": {
      "title": "Member portal",
      "category": "operations",
      "icon": "account_circle",
      "summary": "What members can do: profile, ID card, fees, attendance, schedule and tickets.",
      "file": "member-portal.md",
      "categoryTitle": "Members & operations"
    },
    "finance-ledger": {
      "title": "Finance & ledger",
      "category": "money",
      "icon": "account_balance_wallet",
      "summary": "Track verified income, expenses, vendors, staff salaries and ledger exports.",
      "file": "finance-ledger.md",
      "categoryTitle": "Payments & finance"
    },
    "staff-branches": {
      "title": "Staff, branches & access",
      "category": "admin",
      "icon": "admin_panel_settings",
      "summary": "Add branches, create staff accounts and control what each person can access.",
      "file": "staff-branches.md",
      "categoryTitle": "Administration"
    },
    "communication": {
      "title": "Email, WhatsApp & templates",
      "category": "admin",
      "icon": "forum",
      "summary": "Configure email and WhatsApp, edit message templates and send notifications.",
      "file": "communication.md",
      "categoryTitle": "Administration"
    },
    "notifications": {
      "title": "Notification centre & workflows",
      "category": "admin",
      "icon": "notifications",
      "summary": "Review alerts, notification history and automated workflow settings.",
      "file": "notifications.md",
      "categoryTitle": "Administration"
    },
    "id-cards": {
      "title": "ID cards & public verification",
      "category": "admin",
      "icon": "badge",
      "summary": "Design branded digital ID cards and verify them with a public QR link.",
      "file": "id-cards.md",
      "categoryTitle": "Administration"
    },
    "reports-audit": {
      "title": "Dashboards, reports & audit",
      "category": "admin",
      "icon": "analytics",
      "summary": "Use role dashboards, the export centre and audit logs to run and review the business.",
      "file": "reports-audit.md",
      "categoryTitle": "Administration"
    },
    "branding": {
      "title": "Branding & application configuration",
      "category": "config",
      "icon": "palette",
      "summary": "Apply OxyFit or tenant branding across the app, portals, emails and ID cards.",
      "file": "branding.md",
      "categoryTitle": "Configuration"
    },
    "banner-gallery": {
      "title": "Website banner & Instagram gallery",
      "category": "config",
      "icon": "photo_camera",
      "summary": "Publish a ROOT-controlled announcement banner and a safe Instagram gallery.",
      "file": "banner-gallery.md",
      "categoryTitle": "Configuration"
    },
    "smtp-email": {
      "title": "SMTP & email delivery",
      "category": "config",
      "icon": "mark_email_read",
      "summary": "Set up your mail server, sender identity and test email delivery.",
      "file": "smtp-email.md",
      "categoryTitle": "Configuration"
    },
    "data-export-backup": {
      "title": "Data export, backup & recovery",
      "category": "reference",
      "icon": "backup",
      "summary": "Export your records, download backups and keep recovery copies safe.",
      "file": "data-export-backup.md",
      "categoryTitle": "Data & help"
    },
    "security-privacy": {
      "title": "Security & data protection",
      "category": "reference",
      "icon": "shield_lock",
      "summary": "How OxyFit isolates organisations, protects accounts and verifies payments.",
      "file": "security-privacy.md",
      "categoryTitle": "Data & help"
    },
    "troubleshooting": {
      "title": "Troubleshooting & FAQ",
      "category": "reference",
      "icon": "build_circle",
      "summary": "Fix common sign-in, email, WhatsApp, payment and hosting problems.",
      "file": "troubleshooting.md",
      "categoryTitle": "Data & help"
    },
    "installation-wizard": {
      "title": "Installation wizard",
      "category": "deployment",
      "icon": "rocket_launch",
      "summary": "Install OxyFit with the 10-step wizard, optional demo import and post-install lockdown.",
      "file": "installation-wizard.md",
      "categoryTitle": "Deployment & tenancy"
    },
    "multi-tenant-domains": {
      "title": "Multi-tenant domains & hosting",
      "category": "deployment",
      "icon": "dns",
      "summary": "Map customer subdomains, custom domains, the public website and docs to the right tenant safely.",
      "file": "multi-tenant-domains.md",
      "categoryTitle": "Deployment & tenancy"
    },
    "demo-data-management": {
      "title": "Demo data management",
      "category": "deployment",
      "icon": "dataset",
      "summary": "Import, restore, delete and schedule the clearly marked demo dataset without touching genuine records.",
      "file": "demo-data-management.md",
      "categoryTitle": "Deployment & tenancy"
    },
    "module-access": {
      "title": "Module access & gating",
      "category": "deployment",
      "icon": "toggle_on",
      "summary": "Enable or disable admissions and belt exam modules centrally while keeping data and permissions intact.",
      "file": "module-access.md",
      "categoryTitle": "Deployment & tenancy"
    }
  }
}
JSON, true);
