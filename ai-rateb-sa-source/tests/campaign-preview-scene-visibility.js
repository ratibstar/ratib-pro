'use strict';

const fs = require('fs');
const path = require('path');

function loadJsdom() {
  const candidates = [
    'jsdom',
    path.join(process.env.RATEB_JSDOM_PATH || '', 'jsdom'),
    path.join(process.env.TEMP || process.env.TMP || '', 'rateb-jsdom-test', 'node_modules', 'jsdom'),
  ];
  for (const candidate of candidates) {
    if (!candidate || candidate === 'jsdom') {
      try {
        return require('jsdom');
      } catch (err) {
        continue;
      }
    }
    try {
      return require(candidate);
    } catch (err) {
      // Try the next candidate.
    }
  }
  throw new Error('jsdom is required to execute the dashboard preview event flow');
}

const { JSDOM } = loadJsdom();
const root = path.resolve(__dirname, '..');
const appJs = fs.readFileSync(path.join(root, 'public/assets/js/app.js'), 'utf8');
const expected = {
  5: [1],
  10: [1],
  15: [1, 2],
  20: [1, 2],
  30: [1, 2, 3],
};
const pointsBySeconds = {
  5: 50,
  10: 80,
  15: 110,
  20: 140,
  30: 200,
};

let failed = 0;
let passed = 0;

function assertTrue(cond, msg) {
  if (cond) {
    passed += 1;
    console.log('PASS  ' + msg);
    return;
  }
  failed += 1;
  console.log('FAIL  ' + msg);
}

function sfxMarkup() {
  return [1, 2, 3].map((sceneNo) => {
    const hidden = sceneNo > 1 ? ' hidden' : '';
    const disabled = sceneNo > 1 ? ' disabled' : '';
    return '<label class="muted sfx-cue-row" data-sfx-scene="' + sceneNo + '"' + hidden + '>'
      + '<span>Scene ' + sceneNo + '</span>'
      + '<input type="text" name="sfx_cue[' + sceneNo + ']"' + disabled + '>'
      + '</label>';
  }).join('');
}

function durationSelect() {
  return '<select data-video-seconds>'
    + '<option value="5">5</option>'
    + '<option value="10" selected>10</option>'
    + '<option value="15">15</option>'
    + '<option value="20">20</option>'
    + '<option value="30">30</option>'
    + '</select>';
}

function boot(html) {
  const errors = [];
  const dom = new JSDOM(html, {
    url: 'https://ai.rateb.sa/dashboard',
    runScripts: 'outside-only',
    pretendToBeVisual: true,
  });
  dom.window.addEventListener('error', (event) => {
    errors.push(String(event.error || event.message || 'window error'));
  });
  try {
    dom.window.eval(appJs);
  } catch (err) {
    errors.push(String(err && err.stack ? err.stack : err));
  }
  return { dom, errors };
}

function visibleScenes(root) {
  return [1, 2, 3].filter((sceneNo) => {
    const row = root.querySelector('[data-sfx-scene="' + sceneNo + '"]');
    const input = row ? row.querySelector('input') : null;
    return row && !row.hidden && input && !input.disabled;
  });
}

function changeDuration(window, select, seconds) {
  select.value = String(seconds);
  select.dispatchEvent(new window.Event('change', { bubbles: true }));
}

const dashboardHtml = '<!doctype html><html lang="ar"><head></head><body class="studio page-dash">'
  + '<button type="button" id="theme">theme</button>'
  + '<button type="button" id="lang">AR</button>'
  + '<dialog class="studio-popup campaign-modal" id="campaign-modal" data-campaign-preview="1">'
  + '<div class="studio-popup-card" data-campaign-step-panel="1"></div>'
  + '<div class="studio-popup-card" data-campaign-step-panel="2" data-campaign-video-preview="1">'
  + durationSelect()
  + sfxMarkup()
  + '<p class="notice stage-status" data-campaign-preview-status hidden></p>'
  + '</div></dialog>'
  + '</body></html>';

const dashboard = boot(dashboardHtml);
assertTrue(dashboard.errors.length === 0, 'dashboard preview boots without the points-total element'
  + (dashboard.errors.length ? ': ' + dashboard.errors.join(' | ') : ''));
assertTrue(!dashboard.dom.window.document.querySelector('[data-campaign-points-total]'), 'dashboard fixture omits the points-total element');
assertTrue(typeof dashboard.dom.window.ratebRecalcCampaignPoints === 'function', 'dashboard exposes campaign points recalc');
assertTrue(typeof dashboard.dom.window.ratebRecalcCampaignSfxScenes === 'function', 'dashboard exposes scene visibility recalc');

const preview = dashboard.dom.window.document.querySelector('[data-campaign-video-preview]');
const previewSelect = preview.querySelector('select[data-video-seconds]');
assertTrue(JSON.stringify(visibleScenes(preview)) === JSON.stringify([1]), 'dashboard preview starts with scene 1 only');

Object.keys(expected).forEach((seconds) => {
  changeDuration(dashboard.dom.window, previewSelect, seconds);
  const got = visibleScenes(preview);
  assertTrue(JSON.stringify(got) === JSON.stringify(expected[seconds]),
    'dashboard preview ' + seconds + 's shows scenes ' + expected[seconds].join(','));
});

try {
  dashboard.dom.window.ratebRecalcCampaignPoints();
  assertTrue(true, 'points recalc does not throw when the points-total element is absent');
} catch (err) {
  assertTrue(false, 'points recalc does not throw when the points-total element is absent: ' + err);
}

const campaignHtml = '<!doctype html><html lang="ar"><head></head><body class="page-campaign">'
  + '<button type="button" id="theme">theme</button>'
  + '<button type="button" id="lang">AR</button>'
  + '<p data-campaign-points-total data-price-storyboard="20" data-price-video-5s="30" data-video-seconds="10"></p>'
  + '<strong data-produce-total-value>—</strong>'
  + '<form id="videoGenerate">'
  + '<input type="hidden" id="video-seconds" value="10">'
  + durationSelect()
  + sfxMarkup()
  + '</form>'
  + '</body></html>';

const campaign = boot(campaignHtml);
assertTrue(campaign.errors.length === 0, 'campaign produce UI boots with the points-total element'
  + (campaign.errors.length ? ': ' + campaign.errors.join(' | ') : ''));
const produceForm = campaign.dom.window.document.getElementById('videoGenerate');
const produceSelect = produceForm.querySelector('select[data-video-seconds]');
const produceValue = campaign.dom.window.document.querySelector('[data-produce-total-value]');

Object.keys(expected).forEach((seconds) => {
  changeDuration(campaign.dom.window, produceSelect, seconds);
  const got = visibleScenes(produceForm);
  assertTrue(JSON.stringify(got) === JSON.stringify(expected[seconds]),
    'campaign produce ' + seconds + 's shows scenes ' + expected[seconds].join(','));
  assertTrue(String(produceValue.textContent) === String(pointsBySeconds[seconds]),
    'campaign produce ' + seconds + 's keeps independent points total ' + pointsBySeconds[seconds]);
});

console.log('\n' + passed + ' passed, ' + failed + ' failed');
process.exit(failed > 0 ? 1 : 0);
