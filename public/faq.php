<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['file' => 'faq', 'active' => 'company', 'suffix' => 'FAQ', 'description' => 'Frequently asked questions about OxyFit memberships, payments, setup, security, subscriptions and support.']);
$groups = [
  'Getting started' => [
    ['How quickly can we start?', 'Most businesses are running within a few days: set your plans and branches, invite staff and import members from CSV. Onboarding help is included.'],
    ['Do my members need to install an app?', 'No. The member portal works in any phone or computer browser. Staff can use OxyFit on desktop, tablet and mobile.'],
    ['Can we move our existing member list?', 'Yes. Export your current list as a spreadsheet and import members from CSV. Send us the file and we will help during onboarding.'],
    ['How do subscriptions work?', 'Every module is included in your OxyFit workspace. Subscription options and billing cycles are shared with you during a demo or quote so they match your branches and team. <a href="demo">Book a demo</a> or <a href="contact">contact us</a>.'],
  ],
  'Members & admissions' => [
    ['Can members apply online?', 'Yes. Share your public admission link; applicants fill in their details and documents, and staff approve or reject them in the Applications Console.'],
    ['Do self sign-ups need approval?', 'Only accounts that members create themselves through public sign-up or single sign-on wait for approval. Accounts created by staff are approved immediately.'],
    ['Can we use our own wording for levels and members?', 'Yes. OxyFit adapts labels to your business type and lets you configure terminology, plans and levels.'],
    ['Can we run more than one branch?', 'Yes. Add branches, assign staff to them and use the branch selector to work with one branch or all permitted branches.'],
  ],
  'Payments & fees' => [
    ['Which payment methods can members use?', 'Members can pay by UPI, net banking or bank transfer. Card and online gateways can be connected by your platform provider.'],
    ['When is a payment counted as paid?', 'Only after someone confirms the money arrived. UPI and bank transfers stay in Payment Verification until staff approve them; gateway payments are confirmed by the gateway server notification and authoritative API check.'],
    ['Can members pay in parts?', 'Members pay the full amount due unless a partial payment is requested and approved by a Manager or Admin. An approval lasts 7 days.'],
    ['Do you issue tax invoices?', 'Yes. When tax is enabled for your organisation, receipts become tax invoices showing your registration number and tax split.'],
  ],
  'Communication' => [
    ['How are receipts and reminders sent?', 'OxyFit sends email through your configured SMTP account and WhatsApp messages through the linked WhatsApp bridge. Message templates and notification workflows are configurable.'],
    ['Why are WhatsApp messages not arriving?', 'Open WhatsApp Config and check the connection status. If it shows disconnected, scan the QR code again from the business phone. Keep that phone online.'],
    ['Can we send from our own domain email?', 'Yes. Configure your SMTP host, username, password and from address under Email & SMTP Config, then send a test email.'],
  ],
  'Security & data' => [
    ['Who can see financial data?', 'Access is controlled by role permissions. Total Income is limited to Admin, Global Manager and Branch Manager unless the permission is granted to another role.'],
    ['Is one organisation\'s data separated from another?', 'Yes. Every record is scoped to the organisation and branch, and the server enforces those checks on every request.'],
    ['Are card numbers stored?', 'No. OxyFit never stores card numbers or CVVs. Gateway payments are confirmed by the gateway.'],
    ['Can we export our data?', 'Yes. Exports are available from the relevant lists and the Data Export Center, and you can download a database backup from the app.'],
  ],
  'Support' => [
    ['Where do I report a problem?', 'Use our public <a href="bugs">Bug Tracker</a>, email <a href="mailto:' . oxyE(oxyPublicContactEmail()) . '">' . oxyE(oxyPublicContactEmail()) . '</a>, or use Report a Bug inside the app after logging in.'],
    ['How do I contact the team?', 'Email <a href="mailto:' . oxyE(oxyPublicContactEmail()) . '">' . oxyE(oxyPublicContactEmail()) . '</a>, call <a href="tel:' . oxyE(oxyPublicContactPhoneE164()) . '">' . oxyE(oxyPublicContactPhone()) . '</a> or <a href="' . oxyE(oxyPublicWhatsappUrl()) . '" target="_blank" rel="noopener">chat on WhatsApp</a>. We usually reply within one business day.'],
    ['Where can I read setup steps?', 'The <a href="' . oxyE(OXY_DOCS_URL) . '">OxyFit documentation</a> covers setup, daily work, configuration and troubleshooting step by step.'],
  ],
];
?>
<main id="main">
  <section class="page-hero">
    <div class="container">
      <span class="eyebrow">Help centre</span>
      <h1>Frequently asked questions</h1>
      <p>Straight answers about running your business on OxyFit. Can't find what you need? <a href="contact">Contact our team</a>.</p>
    </div>
  </section>

  <section class="section" style="padding-top:16px">
    <div class="container">
      <div class="faq-groups">
<?php foreach ($groups as $title => $items): ?>
        <div class="faq-group">
          <h2><?= oxyE($title) ?></h2>
          <div class="faq">
<?php foreach ($items as [$q, $a]): ?>
            <details><summary><?= oxyE($q) ?> <span class="material-symbols-outlined">add</span></summary><p><?= $a ?></p></details>
<?php endforeach; ?>
          </div>
        </div>
<?php endforeach; ?>
      </div>
    </div>
  </section>

<?php oxyPublicCta(); ?>
</main>
<?php oxyPublicFooter(); ?>
