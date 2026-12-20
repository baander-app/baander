<?php declare(strict_types=1);
$openingEnd = 'opening-end';
include __DIR__ . '/head.php';
include __DIR__ . '/header.php';
?>
<main id="main" class="homepage">
  <section class="hero" aria-labelledby="intro-title">
    <div class="hero-copy">
      <p class="eyebrow">A home for your media</p>
      <h1 id="intro-title">Your collection.<br>Ready to play.</h1>
      <p class="hero-description">Point Bånder at your music and movies.<br>Browse and play them in your browser, from a server you run.</p>
      <div class="actions">
        <a class="button" href="/docs/operator-guide/getting-started/">Start hosting <span class="arrow" aria-hidden="true">→</span></a>
        <a class="text-action" href="#how-it-works">How Bånder works <span class="arrow" aria-hidden="true">↓</span></a>
      </div>
      <p class="release-note">Pre-release · Install from pre-built images or build from source</p>
    </div>
    <figure class="app-screenshot hero-screenshot">
      <?php
      $screenshot = [
          'name' => 'library',
          'alt' => "Bånder's music library in the browser: the home page with recently played songs, albums and the player.",
      ];
      include __DIR__ . '/screenshot.php';
      ?>
      <figcaption><a href="/features/library/">Music browsing and playback</a> · Captured in Bånder with sample music</figcaption>
    </figure>
  </section>
  <span id="opening-end" hidden></span>

  <section class="home-section eq-carousel" aria-labelledby="equalizer-title" data-carousel>
    <div class="section-intro carousel-intro">
      <p class="eyebrow">The equalizer</p>
      <h2 id="equalizer-title">Find your sound.</h2>
      <p>Start with a preset or adjust the sound yourself. Compare settings and save profiles for the way you listen.</p>
      <a class="text-action" href="/features/equalizer/">Read the equalizer page <span class="arrow" aria-hidden="true">→</span></a>
    </div>
    <div class="carousel-slides">
      <div class="experience-feature carousel-slide" id="eq-graphic" data-carousel-slide data-slide-title="Graphic EQ and input analyzer">
        <div class="section-intro">
          <p class="eyebrow">Graphic EQ and presets</p>
          <h3>A starting point.<br>Then your own adjustments.</h3>
          <p>Choose a preset, then adjust ten frequency bands to shape bass, mids and treble.</p>
          <p>The live input analyzer shows the signal before EQ and gain. View its spectrum alongside the configured EQ curve, check left and right levels, or inspect the stereo phase.</p>
        </div>
        <figure class="app-screenshot feature-screenshot">
          <?php
          $screenshot = [
              'name' => 'equalizer-window',
              'alt' => "Bånder's equalizer page: the live input analyzer, the presets and two device profiles.",
              'loading' => 'lazy',
          ];
          include __DIR__ . '/screenshot.php';
          ?>
          <figcaption>Input analyzer and presets · Captured in Bånder with sample music</figcaption>
        </figure>
      </div>
      <div class="experience-feature carousel-slide" id="eq-parametric" data-carousel-slide data-slide-title="Parametric controls">
        <div class="section-intro">
          <p class="eyebrow">Parametric controls</p>
          <h3>See the shape of your EQ.</h3>
          <p>Switch to the parametric view to work with bands on a response graph. Drag a point to adjust its position and gain, and inspect the selected band's frequency, gain and Q value.</p>
          <p>The curve shows the bands together, so you can see their boosts and cuts in one view.</p>
        </div>
        <figure class="app-screenshot feature-screenshot">
          <?php
          $screenshot = [
              'name' => 'equalizer-window-curve',
              'alt' => "Bånder's parametric equalizer: a response curve with a point for each band and the selected band's frequency, gain and Q.",
              'loading' => 'lazy',
          ];
          include __DIR__ . '/screenshot.php';
          ?>
          <figcaption>Parametric EQ · Captured in Bånder with sample music</figcaption>
        </figure>
      </div>
      <div class="experience-feature carousel-slide" id="eq-processing" data-carousel-slide data-slide-title="Audio processing">
        <div class="section-intro">
          <p class="eyebrow">Audio processing</p>
          <h3>More than frequency bands.</h3>
          <p>Adjust the compressor's threshold, ratio, knee, attack and release. Change stereo width or choose a crossfeed preset for headphone listening.</p>
          <p>A loudness contour boosts bass and treble at low volume. Master gain and optional normalization with a loudness target give you separate controls over level.</p>
        </div>
        <figure class="app-screenshot feature-screenshot">
          <?php
          $screenshot = [
              'name' => 'equalizer-window-dynamics',
              'alt' => "Bånder's audio processing controls: the compressor's five settings, stereo width, crossfeed, loudness and master gain with a loudness target.",
              'loading' => 'lazy',
          ];
          include __DIR__ . '/screenshot.php';
          ?>
          <figcaption>Audio processing · Captured in Bånder with sample music</figcaption>
        </figure>
      </div>
      <div class="experience-feature carousel-slide" id="eq-profiles" data-carousel-slide data-slide-title="A/B comparison and device profiles">
        <div class="section-intro">
          <p class="eyebrow">Compare and keep</p>
          <h3>Hear the difference.<br>Keep what works.</h3>
          <p>Capture two sets of EQ and processing settings in A and B, then switch between them to compare.</p>
          <p>Save your current settings to named device profiles. Keep a profile for your headphones and another for your speakers, and activate the one you want to use.</p>
        </div>
        <figure class="app-screenshot feature-screenshot">
          <?php
          $screenshot = [
              'name' => 'equalizer-window-compare',
              'alt' => "Bånder's ten equalizer bands above the A/B Compare card, with both slots captured.",
              'loading' => 'lazy',
          ];
          include __DIR__ . '/screenshot.php';
          ?>
          <figcaption>Bands and A/B comparison · Captured in Bånder with sample music</figcaption>
        </figure>
      </div>
    </div>
    <div class="carousel-controls" data-carousel-controls hidden>
      <button type="button" class="carousel-arrow" data-carousel-previous aria-label="Previous equalizer feature"><span class="arrow" aria-hidden="true">←</span></button>
      <div class="carousel-dots" role="group" aria-label="Choose an equalizer feature">
        <button type="button" data-carousel-index="0" aria-label="Show graphic EQ and input analyzer" aria-controls="eq-graphic"><span aria-hidden="true"></span></button>
        <button type="button" data-carousel-index="1" aria-label="Show parametric controls" aria-controls="eq-parametric"><span aria-hidden="true"></span></button>
        <button type="button" data-carousel-index="2" aria-label="Show audio processing" aria-controls="eq-processing"><span aria-hidden="true"></span></button>
        <button type="button" data-carousel-index="3" aria-label="Show A/B comparison and device profiles" aria-controls="eq-profiles"><span aria-hidden="true"></span></button>
      </div>
      <button type="button" class="carousel-arrow" data-carousel-next aria-label="Next equalizer feature"><span class="arrow" aria-hidden="true">→</span></button>
      <p class="carousel-status" role="status" data-carousel-status></p>
    </div>
  </section>

  <section class="home-section experience-feature experience-feature-reversed" aria-labelledby="playlists-title">
    <div class="section-intro">
      <p class="eyebrow">Your playlists</p>
      <h2 id="playlists-title">Choose the songs.<br>Share the list.</h2>
      <p>Each playlist has its own page to browse and play.</p>
      <p>Share playlists with other people on your server, and choose whether collaborators can add songs.</p>
      <a class="text-action" href="/features/playlists/">Read the playlists page <span class="arrow" aria-hidden="true">→</span></a>
    </div>
    <figure class="app-screenshot feature-screenshot">
      <?php
      $screenshot = [
          'name' => 'playlists-window',
          'alt' => "Bånder's playlists view in the browser: a playlist's page with its songs, Play all and Share.",
          'loading' => 'lazy',
      ];
      include __DIR__ . '/screenshot.php';
      ?>
      <figcaption>A playlist · Captured in Bånder with sample music</figcaption>
    </figure>
  </section>

  <section class="home-section wide-feature" aria-labelledby="destinations-title">
    <div class="section-intro wide-feature-intro">
      <div>
        <p class="eyebrow">Playback destinations</p>
        <h2 id="destinations-title">Start in one room.<br>Keep listening in another.</h2>
      </div>
      <div>
        <p>Move what's playing to another device where you're signed in to Bånder, such as the living-room computer, a tablet or your phone. The track, the queue, the position and whether it was playing or paused all move with it.</p>
        <p>Pause, play and seek from the device you started on, or bring playback back. Movies move between devices the same way.</p>
        <aside class="feature-note" aria-label="Playback receivers">
          <p><strong>More screens.</strong> AirPlay is available in Safari through the system picker. DLNA receivers work through the local playback companion. Chromecast casting is available in Cast-enabled Chromium browsers when a Cast receiver application is configured. You can also connect an independent <a href="/docs/operator-guide/media/subsonic-api/">Subsonic-compatible client</a> through the server.</p>
        </aside>
        <a class="text-action" href="/features/destinations/">Read the destinations page <span class="arrow" aria-hidden="true">→</span></a>
      </div>
    </div>
    <figure class="app-screenshot feature-screenshot">
      <?php
      $screenshot = [
          'name' => 'destinations-window',
          'alt' => "Bånder's playback destination menu after a move: entries for this browser, Chrome on Linux and Firefox on Linux, which is active, and one that returns playback.",
          'loading' => 'lazy',
      ];
      include __DIR__ . '/screenshot.php';
      ?>
      <figcaption>Playback destinations · Captured in Bånder with sample music</figcaption>
    </figure>
  </section>

  <section class="home-section differentiators-section" aria-labelledby="differentiators-title">
    <div class="section-intro">
      <p class="eyebrow">Why Bånder</p>
      <h2 id="differentiators-title">Built to be yours.</h2>
      <p>A player that takes sound seriously, playback that follows you, films that keep their discs' menus, and a server with nothing to sell you.</p>
    </div>
    <div class="differentiators">
      <a href="/features/equalizer/"><h3>Sound you can shape</h3><p>Ten graphic or parametric bands, a compressor, stereo width, crossfeed, loudness contour and named profiles for each device.</p><span class="arrow" aria-hidden="true">→</span></a>
      <a href="/features/destinations/"><h3>Playback that moves with you</h3><p>Send the song, queue and position to another signed-in Bånder browser and keep control from the first. Use Safari AirPlay through the system picker, the local playback companion for DLNA receivers, or a Subsonic-compatible client for Chromecast and DLNA receivers.</p><span class="arrow" aria-hidden="true">→</span></a>
      <a href="/features/disc-menus/"><h3>Discs played as discs</h3><p>DVD warnings, introductions, menus, scene selection and extras run in the browser, with the disc's own buttons driven by keyboard or mouse.</p><span class="arrow" aria-hidden="true">→</span></a>
      <a href="/docs/operator-guide/getting-started/installation/"><h3>Nothing to sell you</h3><p>No vendor account, no ads, no subscription and no first-party telemetry. Run it on your host and connect only the services you choose.</p><span class="arrow" aria-hidden="true">→</span></a>
    </div>
  </section>

  <section id="how-it-works" class="home-section operating-model" aria-labelledby="how-title">
    <div class="section-intro">
      <p class="eyebrow">From files to playback</p>
      <h2 id="how-title">Your files. A connected library.</h2>
      <p>You provide the media and run the server. Bånder brings your music and movies into a catalog you can browse and play in your web browser.</p>
      <a class="text-action" href="/docs/operator-guide/getting-started/understanding-baander/">Understand your instance <span class="arrow" aria-hidden="true">→</span></a>
    </div>
    <ol class="process-list">
      <li><span class="step-number" aria-hidden="true">01</span><div><h3>Connect your media</h3><p>Add a library pointing to your media files. A scan discovers what's there; background work adds it to the catalog.</p></div></li>
      <li><span class="step-number" aria-hidden="true">02</span><div><h3>Browse your collection</h3><p>Explore music and movies in the browser. Optional providers can add metadata, artwork and lyrics.</p></div></li>
      <li><span class="step-number" aria-hidden="true">03</span><div><h3>Choose something to play</h3><p>Play from the original file, or use converted audio and video prepared by the worker deployment.</p></div></li>
    </ol>
  </section>

  <section class="home-section hosting" aria-labelledby="hosting-title">
    <div class="section-intro">
      <p class="eyebrow">Running Bånder</p>
      <h2 id="hosting-title">Know what you're hosting.</h2>
      <p>Bånder is pre-release software. Install it from one Docker Compose file with pre-built images, or build its images from source and start them through the deployment preset from one private configuration that holds its secrets, sizes and network address.</p>
      <p>The web application uses PostgreSQL and Redis. Background work runs in a separate control and execution worker pair that shares the media and output storage; the preset starts and stops that pair together with the web services. Already running another media server? The <a href="/docs/operator-guide/getting-started/migrating-to-baander/">migration guides</a> cover bringing your files and accounts across.</p>
      <a class="button" href="/docs/operator-guide/getting-started/">Read the installation guide <span class="arrow" aria-hidden="true">→</span></a>
    </div>
    <div class="hosting-reference">
      <p class="eyebrow">Before your first scan</p>
      <a href="/docs/operator-guide/getting-started/understanding-baander/"><span>The components</span><span class="arrow" aria-hidden="true">↗</span></a>
      <a href="/docs/operator-guide/getting-started/storage-and-data/"><span>Storage and data</span><span class="arrow" aria-hidden="true">↗</span></a>
      <a href="/docs/operator-guide/workers/background-work/"><span>Background work</span><span class="arrow" aria-hidden="true">↗</span></a>
      <p>Use the guide's checkpoints to verify your installation, catalog and playback.</p>
    </div>
  </section>

  <section class="home-section manual-intro" aria-labelledby="manual-title">
    <div class="section-intro">
      <p class="eyebrow">The Bånder manual</p>
      <h2 id="manual-title">Make yourself at home.</h2>
      <p>Understand your instance, install it and keep it running. Start at the beginning or go straight to the task in front of you.</p>
      <a class="text-action" href="/docs/operator-guide/">Open the operator manual <span class="arrow" aria-hidden="true">→</span></a>
    </div>
    <div class="manual-chapters">
      <a href="/docs/operator-guide/getting-started/"><span class="eyebrow">Get started</span><h3>Install your instance</h3><span class="arrow" aria-hidden="true">→</span></a>
      <a href="/docs/operator-guide/media/library-management/"><span class="eyebrow">Your collection</span><h3>Add and scan libraries</h3><span class="arrow" aria-hidden="true">→</span></a>
      <a href="/docs/operator-guide/operations/"><span class="eyebrow">Day to day</span><h3>Observe your instance</h3><span class="arrow" aria-hidden="true">→</span></a>
      <a href="/docs/operator-guide/maintenance/backup-and-recovery/"><span class="eyebrow">Maintenance</span><h3>Back up and recover</h3><span class="arrow" aria-hidden="true">→</span></a>
    </div>
    <p class="developer-path">Working on Bånder itself? <a href="/docs/developer-guide/">Read the developer guide <span class="arrow" aria-hidden="true">→</span></a></p>
  </section>
</main>
<?php include __DIR__ . '/footer.php'; ?>
