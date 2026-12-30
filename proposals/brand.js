/*
 * proposals/brand.js -- the CodeBlue brand rules for every proposal Proposal
 * Creator produces (added 2026-12-11).
 *
 * This file is the single source of truth for how a proposal LOOKS: logo,
 * colors, fonts, cover treatment, section order and fixed wording for each of
 * the two proposal types. The AI never chooses any of this -- it only writes
 * the words (see api/generate-core.php) -- so every proposal follows the
 * brand no matter what a rep types.
 *
 * Used by the on-screen preview, print/PDF (print.html), and the Word and
 * HTML exports (export.js). proposal-doc.css reads the colors and fonts below
 * as CSS custom properties (--pd-*), set per proposal type.
 */
(function () {
  'use strict';

  // The standard green, blue and red live in ONE place, Design Studio's
  // brand.js (loaded first), so proposals and marketing pieces always match.
  var C = window.STUDIO_BRAND.C;

  var COMMON = {
    company: 'CodeBlue Technology',
    website: 'codebluetechnology.com',
    phone: '(804) 521-7660',
    supportEmail: 'Service@codebluetechnology.com',
    legalUrl: 'codebluetechnology.com/legal',
    logo: { color: '/assets/brand/codeblue-logo-color.png', white: '/assets/brand/codeblue-logo-white.png' },
    fonts: {
      // Google Fonts families; heading + body. Word export falls back to the
      // docx fonts below when these aren't installed on the reader's PC.
      cssUrl: 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap',
      heading: "'Plus Jakarta Sans', 'Inter', Arial, sans-serif",
      body: "'Inter', Arial, sans-serif",
      docxHeading: 'Plus Jakarta Sans',
      docxBody: 'Inter',
      docxFallback: 'Arial'
    },
    acceptanceText: 'This proposal, together with CodeBlue’s Master Services Agreement and applicable Service Attachments (available at codebluetechnology.com/legal), forms the full agreement between CodeBlue Technology and the customer identified above once accepted.',
    // Cover designs a rep can pick (prefs.cover).
    covers: [['bands', 'CodeBlue bands'], ['classic', 'Solid blue']],
    footerText: 'CodeBlue Technology · codebluetechnology.com · (804) 521-7660',
    confidentialText: 'Confidential — prepared exclusively for {customer}.'
  };

  var TYPES = {
    custom: {
      id: 'custom',
      label: 'Custom Solution',
      eyebrow: 'Custom Solution Proposal',
      colors: {
        primary: C.blue,         // headings, rules, table heads
        primaryDeep: C.blue,     // dark panels, classic cover
        accent: C.green,         // bars, dots, highlights
        accentInk: '#4A6124',    // the green, darkened for small text (AA on green tint)
        accent2: C.red,          // small labels, challenges, third accent
        tint: C.tintblue,
        tint2: C.tintgreen,
        text: '#1A2238',
        muted: '#5A6275',
        rule: '#DDE2EC',
        coverText: '#FFFFFF'
      },
      cover: { image: null },
      // Order sections render in. Ids match prefs.sections keys.
      order: ['executive_summary', 'situation', 'solution_overview', 'outcomes', 'products', 'program',
              'investment', 'timeline', 'why_codeblue', 'assumptions', 'next_steps', 'acceptance'],
      headings: {
        executive_summary: 'Executive Summary',
        outcomes: 'What This Means for You',
        products: 'Solution Components',
        program: null,              // uses the program name
        investment: 'Your Investment',
        timeline: 'Implementation Timeline',
        why_codeblue: 'Why CodeBlue',
        assumptions: 'Assumptions & Dependencies',
        next_steps: 'Next Steps',
        acceptance: 'Acceptance'
      }
    },
    peoplefirst: {
      id: 'peoplefirst',
      label: 'PeopleFirst Solution',
      eyebrow: 'PeopleFirst Solution Proposal',
      colors: {
        primary: C.blue,         // headings, rules, table heads
        primaryDeep: C.blue,     // dark panels, classic cover
        accent: C.green,         // bars, dots, highlights
        accentInk: '#4A6124',    // the green, darkened for small text (AA on green tint)
        accent2: C.red,          // small labels, challenges, third accent
        tint: C.tintblue,
        tint2: C.tintgreen,
        text: '#1A2238',
        muted: '#5A6275',
        rule: '#DDE2EC',
        coverText: '#FFFFFF'
      },
      cover: { image: '/assets/peoplefirst-illustration.png' },
      order: ['executive_summary', 'program', 'outcomes', 'situation', 'solution_overview', 'products',
              'investment', 'timeline', 'why_codeblue', 'assumptions', 'next_steps', 'acceptance'],
      headings: {
        executive_summary: 'Executive Summary',
        outcomes: 'What Your Team Gains',
        products: 'What’s Included in Your Solution',
        program: null,
        investment: 'Your Monthly Investment',
        timeline: 'Getting Started',
        why_codeblue: 'Why CodeBlue',
        assumptions: 'Assumptions & Dependencies',
        next_steps: 'Next Steps',
        acceptance: 'Acceptance'
      }
    }
  };

  window.CB_PROPOSAL_BRAND = {
    common: COMMON,
    types: TYPES,
    forType: function (t) { return TYPES[t] || TYPES.custom; }
  };
})();
