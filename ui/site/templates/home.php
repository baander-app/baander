<?php declare(strict_types=1);
$openingEnd = 'opening-end';
$page['script'] = 'copy-command.js';
include __DIR__ . '/head.php';
include __DIR__ . '/header.php';
?>
<main id="main" class="homepage" data-pagefind-body data-pagefind-meta="label:Bånder" data-pagefind-filter="part:home">
  <section class="hero" aria-labelledby="intro-title">
    <div class="hero-copy">
      <h1 id="intro-title" data-pagefind-meta="title:Homepage">Your collection.<br>Ready to play.</h1>
      <p class="hero-description">Bånder is a media server you run yourself. Point it at the folders with your music and films, and play them in your browser.</p>
      <div class="actions">
        <a class="button" href="<?= $escape($site['menu']['install']) ?>">Install Bånder <?= $arrow() ?></a>
        <a class="text-action" href="/features/">See all features <?= $arrow() ?></a>
      </div>
      <p class="release-note">Free and open source under <a href="https://github.com/baander-app/baander/blob/master/LICENSE.md">Apache-2.0</a>. Pre-release: its developer uses it every day, but there is no promise yet that an update fits your data, so keep a backup.</p>
    </div>
    <figure class="app-screenshot hero-screenshot">
      <?php
      $screenshot = [
          'name' => 'library',
          'alt' => "Bånder's music library in the browser: the home page with recently played songs, albums and the player.",
      ];
      include __DIR__ . '/screenshot.php';
      ?>
      <figcaption>The <a href="/features/library/">music library</a>, here with invented sample albums.</figcaption>
    </figure>
  </section>
  <span id="opening-end" hidden></span>

  <section class="home-section" aria-labelledby="reasons-title">
    <div class="section-intro">
      <h2 id="reasons-title">Built to be yours.</h2>
    </div>
    <ul class="rows">
      <li><a href="/features/disc-menus/"><h3>Discs that stay discs</h3><p>A DVD backup opens with its own menu, and you choose scenes and extras with the disc's own buttons.</p><?= $arrow() ?></a></li>
      <li><a href="/features/destinations/"><h3>Playback that moves with you</h3><p>Send the song, the queue and the position to another browser, and keep the controls in your hand.</p><?= $arrow() ?></a></li>
      <li><a href="/features/equalizer/"><h3>Sound you can shape</h3><p>Start from a preset or draw a curve, and keep one profile for headphones and another for speakers.</p><?= $arrow() ?></a></li>
      <li><a href="/features/parties/"><h3>Company, if you want it</h3><p>Start a watch party or a jam. Everyone follows the same queue, each on their own device.</p><?= $arrow() ?></a></li>
      <li><a href="<?= $escape($site['repositoryUrl']) ?>"><h3>Nothing to sell you</h3><p>No ads, no subscription and no account with a vendor. The code is open for you to read and change.</p><?= $arrow('out') ?></a></li>
    </ul>
  </section>

  <section class="home-section wide-feature" aria-labelledby="films-title">
    <div class="section-intro wide-feature-intro">
      <h2 id="films-title">Your films.<br>Even their menus.</h2>
      <div>
        <p>Films have a library of their own. Posters and details come from files beside the film or, with a key of yours, from TMDB. In the player you pick the quality, the sound track and the subtitles.</p>
        <p>A DVD backup also plays the way the disc did: the warnings, the intro, then the menu with its music. Choose a scene with the arrow keys or the mouse. Blu-ray menus have only run on test discs so far.</p>
        <div class="section-links">
          <a class="text-action" href="/features/movies/">Your films in Bånder <?= $arrow() ?></a>
          <a class="text-action" href="/features/disc-menus/">How disc menus work <?= $arrow() ?></a>
        </div>
      </div>
    </div>
    <figure class="app-screenshot feature-screenshot">
      <?php
      $screenshot = [
          'name' => 'disc-menus',
          'alt' => "The main menu of a DVD in Bånder: a castle at night with the disc's own buttons, Play Movie highlighted.",
          'loading' => 'lazy',
      ];
      include __DIR__ . '/screenshot.php';
      ?>
      <figcaption>The menu of a DVD, played from a backup in the project owner's collection.</figcaption>
    </figure>
  </section>

  <section class="home-section wide-feature" aria-labelledby="destinations-title">
    <div class="section-intro wide-feature-intro">
      <h2 id="destinations-title">Start in one room.<br>Keep listening in another.</h2>
      <div>
        <p>Pick another browser where you are signed in, and what is playing goes on there: the same song or film, at the same place, with the queue behind it. The device in your hand stays the remote control.</p>
        <p>On a phone you use the browser; an Android app is in development. For the Linux desktop and the TV there is an app that has no download yet, so you build it from source.</p>
        <div class="section-links">
          <a class="text-action" href="/features/destinations/">How playback moves <?= $arrow() ?></a>
          <a class="text-action" href="/features/native-client/">The desktop and TV app <?= $arrow() ?></a>
        </div>
      </div>
    </div>
    <figure class="app-screenshot feature-screenshot">
      <?php
      $screenshot = [
          'name' => 'destinations-window',
          'alt' => 'Bånder with a menu open beside the volume: this browser, Chrome on Linux and Firefox on Linux, which is playing, and an entry that brings playback back.',
          'loading' => 'lazy',
      ];
      include __DIR__ . '/screenshot.php';
      ?>
      <figcaption>Choosing the device that plays.</figcaption>
    </figure>
  </section>

  <section class="home-section wide-feature" aria-labelledby="equalizer-title">
    <div class="section-intro wide-feature-intro">
      <h2 id="equalizer-title">Find your sound.</h2>
      <div>
        <p>Drag a point and hear the change. Add compression, stereo width or crossfeed, and compare two versions before you keep one.</p>
        <div class="section-links">
          <a class="text-action" href="/features/equalizer/">See the equalizer <?= $arrow() ?></a>
        </div>
      </div>
    </div>
    <figure class="app-screenshot feature-screenshot">
      <?php
      $screenshot = [
          'name' => 'equalizer-window',
          'alt' => "Bånder's equalizer: the spectrum of the music that plays with the curve over it, and the presets and profiles below.",
          'loading' => 'lazy',
      ];
      include __DIR__ . '/screenshot.php';
      ?>
      <figcaption>The equalizer with the spectrum of the song that plays.</figcaption>
    </figure>
  </section>

  <section class="home-section" id="what-you-need" aria-labelledby="needs-title">
    <div class="section-intro wide-feature-intro">
      <h2 id="needs-title">One command.<br>Your own server.</h2>
      <p>It starts the web server, a database, Redis and the workers that scan and convert your files, all in Docker. Then it prints the address, <code>http://localhost:8080</code> on that computer, and the name and password of your administrator account. Add <code><span>-s</span> <span>--</span> <span>--media /path/to/music</span></code> after <code>bash</code>, and it scans a first folder too, right where it is.</p>
    </div>
    <div class="command" data-copy>
      <pre><code>curl -fsSL https://baander.app/install.sh | bash</code></pre>
      <button type="button" data-copy-button hidden>Copy</button>
      <span class="visually-hidden" role="status" data-copy-status></span>
    </div>
    <dl class="needs">
      <div>
        <dt>A Linux computer</dt>
        <dd>64-bit, with cgroup v2, Docker Compose and Docker running rootful. Images for ARM exist, but nobody has tried them on ARM hardware yet.</dd>
      </div>
      <div>
        <dt>Memory</dt>
        <dd>The installer sets up for 16 GB. For 4 GB, end the command with <code><span>bash -s</span> <span>--</span> <span>--size 4</span> <span>--capability remux</span></code>: video is then not converted, and the goal is one stream. We have not finished testing any size.</dd>
      </div>
      <div>
        <dt>Your music and films</dt>
        <dd>They stay in the folders they are in, and Bånder only reads them. Folders on a network share have not been tried yet. Docker needs room for Bånder itself, its database and converted films.</dd>
      </div>
      <div>
        <dt>An address for your other devices</dt>
        <dd>A new server answers only on the computer it runs on. A laptop, a phone or a TV needs an address for it, and the web app signs in there only over HTTPS.</dd>
      </div>
    </dl>
    <div class="section-links">
      <a class="text-action" href="<?= $escape($site['menu']['install']) ?>">The installation guide <?= $arrow() ?></a>
      <a class="text-action" href="/docs/operator-guide/getting-started/system-requirements/">What you need <?= $arrow() ?></a>
      <a class="text-action" href="/docs/operator-guide/getting-started/connecting-a-phone-or-tv/">Connect a phone or TV <?= $arrow() ?></a>
    </div>
  </section>

  <section class="home-section" aria-labelledby="moving-title">
    <div class="section-intro wide-feature-intro">
      <h2 id="moving-title">Try it beside the server you have.</h2>
      <div>
        <p>Bånder only reads your folders, so your files stay as they are and your old server can keep running on them while you compare the two. Accounts, play history, favorites and playlists do not come along.</p>
        <div class="section-links">
          <a class="text-action" href="/docs/operator-guide/getting-started/migrating-to-baander/">How the two run side by side <?= $arrow() ?></a>
        </div>
      </div>
    </div>
  </section>

  <section class="home-section" id="invited" aria-labelledby="invited-title">
    <div class="section-intro wide-feature-intro">
      <h2 id="invited-title">Invited to a server</h2>
      <div>
        <p>Did somebody send you a link? Then their server already runs, and you need nothing from this page. Open the link in your browser, on a phone or a computer.</p>
        <p>Sign in to the account they made for you, or set up your guest account there. A guest link works once and for 24 hours; if yours has run out, ask for a new one.</p>
        <div class="section-links">
          <a class="text-action" href="/features/#together">What you can do together <?= $arrow() ?></a>
        </div>
      </div>
    </div>
  </section>

  <?php
  $requirementsAreAbove = true;
  include __DIR__ . '/invitation.php';
  ?>
</main>
<?php include __DIR__ . '/footer.php'; ?>
