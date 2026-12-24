<?php
require __DIR__ . '/_layout.php';
oxyPublicHeader(['suffix' => 'About', 'tagline' => '', 'description' => 'Learn about OxyFit Manager — why we built it, what drives us, and our commitment to India\'s martial-arts and fitness academies.']);
?>

  <!-- ===== MAIN ===== -->
  <main id="main">

    <!-- PAGE HERO -->
    <section class="page-hero" aria-labelledby="page-heading">
      <div class="container">
        <nav class="breadcrumb" aria-label="Breadcrumb">
          <a href="index.php">Home</a>
          <span class="material-symbols-outlined">chevron_right</span>
          <span aria-current="page">About</span>
        </nav>
        <div class="eyebrow"><span class="material-symbols-outlined">groups</span> Our story</div>
        <h1 id="page-heading">Built by practitioners, for academies</h1>
        <p class="lede">OxyFit Manager exists because running a martial-arts academy deserves purpose-built software — not a patched-together mix of spreadsheets, WhatsApp groups and generic billing tools.</p>
      </div>
    </section>

    <!-- MISSION SPLIT -->
    <section class="section" aria-labelledby="mission-heading">
      <div class="container">
        <div class="about-split">
          <div class="fade-up">
            <div class="kicker"><span class="material-symbols-outlined">flag</span> Our mission</div>
            <h2 id="mission-heading">Give every academy the tools to run professionally</h2>
            <p style="color:var(--slate-600);margin:16px 0;font-size:1.02rem;line-height:1.72">India has thousands of martial-arts academies, fitness clubs and training centres. Most of them are run by passionate instructors who deserve modern management software — but traditional gym-management SaaS was designed for large Western fitness chains, not for a single-location karate school or a multi-branch MMA academy serving a few hundred members.</p>
            <p style="color:var(--slate-600);margin:16px 0;font-size:1.02rem;line-height:1.72">OxyFit was built from the ground up for this market: role-based, mobile-first, priced in Indian rupees and built to run on any device without expensive hardware.</p>
            <ul class="card-list" style="margin-top:20px">
              <li><span class="material-symbols-outlined">check_circle</span><span>India-first pricing in INR</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>No hardware required beyond a browser</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>Designed for multi-branch operations</span></li>
              <li><span class="material-symbols-outlined">check_circle</span><span>WhatsApp integration for Indian communication habits</span></li>
            </ul>
          </div>
          <div class="fade-up">
            <div class="shot">
              <img src="assets/img/preview-dashboard.jpg" alt="OxyFit Manager dashboard overview" loading="lazy">
              <div class="shot-caption">OxyFit Manager — the role-based dashboard every staff member sees when they sign in.</div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- VALUES -->
    <section class="section section-alt" aria-labelledby="values-heading">
      <div class="container">
        <div class="section-head center fade-up">
          <div class="eyebrow"><span class="material-symbols-outlined">favorite</span> Our values</div>
          <h2 id="values-heading">What drives every decision we make</h2>
        </div>
        <div class="value-grid">
          <div class="value-card fade-up">
            <div class="val-ico"><span class="material-symbols-outlined">verified</span></div>
            <h3>Reliability first</h3>
            <p>Your academy runs every day. OxyFit is built to be dependable, with stable data and predictable behaviour your team can trust.</p>
          </div>
          <div class="value-card fade-up">
            <div class="val-ico"><span class="material-symbols-outlined">lock</span></div>
            <h3>Privacy by design</h3>
            <p>Student records, financial data and medical notes are sensitive. We handle all data with appropriate security controls and minimal collection.</p>
          </div>
          <div class="value-card fade-up">
            <div class="val-ico"><span class="material-symbols-outlined">speed</span></div>
            <h3>Fast to learn</h3>
            <p>A receptionist should be able to mark attendance and collect a fee on day one. We obsess over clear workflows and intuitive interfaces.</p>
          </div>
          <div class="value-card fade-up">
            <div class="val-ico"><span class="material-symbols-outlined">currency_rupee</span></div>
            <h3>Honest pricing</h3>
            <p>No feature gating, no surprise add-ons. One plan, all features, billed at a price that reflects the Indian market.</p>
          </div>
          <div class="value-card fade-up">
            <div class="val-ico"><span class="material-symbols-outlined">support_agent</span></div>
            <h3>Responsive support</h3>
            <p>When something goes wrong, you need a real response — not a support ticket that sits in a queue for three days.</p>
          </div>
          <div class="value-card fade-up">
            <div class="val-ico"><span class="material-symbols-outlined">sports_martial_arts</span></div>
            <h3>Academy DNA</h3>
            <p>The language, workflows and features in OxyFit reflect how martial-arts academies actually operate — not how generic software assumes they do.</p>
          </div>
        </div>
      </div>
    </section>

    <!-- TIMELINE -->
    <section class="section" aria-labelledby="timeline-heading">
      <div class="container" style="max-width:720px">
        <div class="section-head fade-up">
          <div class="eyebrow"><span class="material-symbols-outlined">history</span> Our journey</div>
          <h2 id="timeline-heading">How OxyFit grew</h2>
        </div>
        <div class="timeline">
          <div class="timeline-item">
            <div class="timeline-dot"><span class="material-symbols-outlined">lightbulb</span></div>
            <div class="timeline-body">
              <h4>The problem identified</h4>
              <p>Academy owners were juggling WhatsApp groups, paper registers and a patchwork of unconnected apps. The gap was clear: no single tool existed for Indian martial-arts academies.</p>
            </div>
          </div>
          <div class="timeline-item">
            <div class="timeline-dot"><span class="material-symbols-outlined">code</span></div>
            <div class="timeline-body">
              <h4>First version built</h4>
              <p>The core modules — student directory, attendance, admissions and fees — were built for a pilot academy. The feedback shaped the product from day one.</p>
            </div>
          </div>
          <div class="timeline-item">
            <div class="timeline-dot"><span class="material-symbols-outlined">badge</span></div>
            <div class="timeline-body">
              <h4>ID cards &amp; QR verification</h4>
              <p>Print-ready ID cards with QR-linked public profiles were added after academies asked for a way to verify members at tournaments and events.</p>
            </div>
          </div>
          <div class="timeline-item">
            <div class="timeline-dot"><span class="material-symbols-outlined">account_tree</span></div>
            <div class="timeline-body">
              <h4>Multi-branch &amp; full RBAC</h4>
              <p>As academies grew, so did OxyFit. Multi-branch support, granular role permissions and a Global Manager role were added to handle growing operations.</p>
            </div>
          </div>
          <div class="timeline-item" style="padding-bottom:0">
            <div class="timeline-dot"><span class="material-symbols-outlined">rocket_launch</span></div>
            <div class="timeline-body">
              <h4>OxyFit Manager — today</h4>
              <p>A complete, role-aware platform for Indian martial-arts and fitness academies: attendance, admissions, belt exams, ID cards, finance, communications and support — all in one subscription.</p>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- CTA -->
    <section class="section-tight">
      <div class="container">
        <div class="cta-band">
          <div>
            <h2>Join academies running on OxyFit</h2>
            <p>Book a free demo and see the platform built specifically for your type of academy.</p>
          </div>
          <div class="cta-actions">
            <a href="demo.php" class="btn btn-primary btn-lg"><span class="material-symbols-outlined">calendar_month</span> Book a demo</a>
            <a href="support.php" class="btn btn-secondary btn-lg"><span class="material-symbols-outlined">mail</span> Get in touch</a>
          </div>
        </div>
      </div>
    </section>

  </main>

  <!-- ===== FOOTER ===== -->

<?php oxyPublicFooter(); ?>
