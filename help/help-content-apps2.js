/* Help Center content, part 4: Client Finance and Marketing. See help-content.js for the field list. */
(function () {
  window.HELP_SECTIONS = window.HELP_SECTIONS || [];
  window.HELP_SECTIONS.push(
    {
      id: 'client-finance', title: 'Finance: Client Finance (restricted)',
      intro: 'A per-customer financial dashboard synced live from ConnectWise, plus portfolio-wide revenue gauges. Only people on the same access list as Commissions can open it.',
      articles: [
        { id: 'cf-access', title: 'Who can open Client Finance',
          def: 'Client Finance is limited to the same 4 people as Commissions, enforced on the server.',
          where: 'Hub home > Finance > Client Finance (the Finance menu item only shows if you have access).', link: { href: '../client-finance/', label: 'Open Client Finance' },
          why: 'Keeps a customer’s financial detail private.', steps: ['Sign in, click Finance, then click Client Finance.'], notes: ['If you do not have access you will see a message to ask Michael Bergamo.'],
          added: '2026-10-16', updated: '2026-10-16', kw: ['access', 'permission', 'restricted'] },
        { id: 'cf-home', title: 'Searching a customer and the 5 sections',
          def: 'Search for a customer, then see 5 cards once each syncs: Standard Invoices, Product Sales, Agreement Invoicing, Credits and Opportunities.',
          where: 'Client Finance home screen.', link: { href: '../client-finance/', label: 'Open Client Finance' },
          why: 'Pull up a customer’s real financial picture live, during a client meeting.',
          steps: ['Search by company or contact name and pick the customer.', 'The dashboard auto-syncs from ConnectWise on first open.', 'Click a section card once it lights up to see its chart and line detail.'],
          notes: ['Standard Invoices is T&M billing with a 6-month trend.', 'Product Sales is Sales Order dollars year over year, with line-level detail (what was sold, cost, price, margin, and which Sales Order/Opportunity it came from).', 'Agreement Invoicing shows every agreement’s own trend and addition-level detail.', 'Credits are Credit Memo invoices with the same 6-month trend.', 'Opportunities flags Computer or Networking hardware sold 3+ years ago; Push to Relationships creates a to-do there for a proactive upgrade conversation, with a link back to this exact dashboard.'],
          added: '2026-10-16', updated: '2026-10-16', kw: ['sync', 'invoices', 'agreements', 'credits', 'opportunities', 'customer'] },
        { id: 'cf-gauges', title: 'Front-page gauges: Recurring, Annual, Sales Order Revenue',
          def: 'Three portfolio-wide gauges under customer search — Recurring Revenue (last closed month), Annual Revenue (year to date, net of credits), Sales Order Revenue (year to date) — each opening a sortable popover you can expand line by line.',
          where: 'Client Finance home screen, under the search box.', link: { href: '../client-finance/', label: 'Open Client Finance' },
          why: 'See how the whole book is doing without opening one customer at a time.',
          steps: ['Click a gauge card to open its popover.', 'Rows are sorted by total, highest first.', 'Click a row to expand its product-line detail.', 'Click Sync all customers now to refresh every customer’s data (anyone with Client Finance access can run this).'],
          notes: ['Recurring Revenue is real invoiced Agreement-category dollars for one month — not a smoothed estimate, so a customer billed quarterly or annually shows as a spike in whichever month that invoice lands.', 'Annual Revenue sums all invoice types for the current calendar year and subtracts credits.', 'Sales Order Revenue uses the real ConnectWise Sales Order record, not a re-derived invoice total, so an order spanning more than one invoice is still counted once.', 'Each gauge shows a coverage/freshness note — a customer nobody has synced yet (via opening their dashboard or a bulk sync) will not be reflected until it is.'],
          added: '2026-10-21', updated: '2026-11-06', kw: ['gauges', 'revenue', 'mrr', 'recurring', 'annual', 'sales order', 'sync', 'bulk sync'] }
      ]
    },
    {
      id: 'marketing', title: 'Marketing',
      intro: 'A filing cabinet of marketing collateral, organized by service pillar, with upload/download/search, a recoverable Trash, and sending a document to a company contact by email.',
      articles: [
        { id: 'mkt-filing-cabinet', title: 'Pillars, folders and documents',
          def: '6 pillar tabs — IT Services, Data Center Services, Premise Security Services, Data Cabling Services, Voice over IP Services, and General / Company-Wide — each with folders, subfolders and documents you can sort by name, type or date, or search across every folder.',
          where: 'Hub home > Marketing.', link: { href: '../marketing/', label: 'Open Marketing' },
          why: 'One organized place for every brochure, rate sheet and proposal template CodeBlue uses, instead of scattered email attachments.',
          steps: ['Click a pillar tab, then a folder.', 'Click + New Folder to add a subfolder, or the pencil icon to rename one.', 'Drag a file onto the page, or click Upload, to add a document (up to 100 MB).', 'Click a column header to sort by Name, Type or Date.', 'Use the search box to find a file by name across every folder.', 'Click Download on a row to save a copy.'],
          notes: ['Every signed-in rep can create, rename and upload — there is no restricted-access list for Marketing.', 'Supported types: PDF, Word, Excel, PowerPoint, images, Visio, OpenDocument formats, csv/txt/rtf and zip.'],
          added: '2026-11-12', updated: '2026-11-12', kw: ['filing cabinet', 'folders', 'pillars', 'upload', 'download', 'search', 'sort'] },
        { id: 'mkt-trash', title: 'Deleting folders and documents (Trash)',
          def: 'Deleting a folder or document moves it to Trash instead of removing it right away; a separate Purge action is what actually, permanently deletes it.',
          where: 'Marketing, the trash-can icon on a folder or document, and the Trash view.', link: { href: '../marketing/', label: 'Open Marketing' },
          why: 'Makes it safe to clean up folders and files routinely without one wrong click losing something for good.',
          steps: ['Click the trash-can icon on a folder or document to move it to Trash (deleting a folder takes everything inside it with it).', 'Open Trash to see everything removed.', 'Click Restore to bring it back.', 'Click Purge to permanently delete it — this cannot be undone.'],
          notes: ['Restoring a folder brings back everything that was inside it when it was trashed.', 'Purge is the only action here that is truly permanent.'],
          added: '2026-11-12', updated: '2026-11-12', kw: ['delete', 'trash', 'restore', 'purge', 'remove'] },
        { id: 'mkt-send-email', title: 'Send a document to a company contact',
          def: 'From any document, search for a company, pick one of its contacts who has an email on file, add an optional note, and send it by email.',
          where: 'Marketing, the Send (envelope) icon on a document row.', link: { href: '../marketing/', label: 'Open Marketing' },
          why: 'Get a brochure or rate sheet straight to a prospect or customer contact without leaving Marketing or attaching it to a separate email yourself.',
          steps: ['Click the Send icon on a document.', 'Search for the company by name.', 'Pick a contact — contacts with no email on file are shown but cannot be picked.', 'Add an optional note, then Send.'],
          notes: ['The email comes from CodeBlue’s shared mail account, but replies go back to you — Reply-To is set to the sending rep.', 'Documents over 3 MB cannot be emailed (Microsoft’s own limit on the mail account) — download and share those another way instead.', 'Company/contact search is not limited by territory — any rep can send collateral to any company.'],
          added: '2026-11-12', updated: '2026-11-12', kw: ['send', 'email', 'contact', 'company', 'attach'] },
        { id: 'mkt-send-history', title: 'Send history (what has already been sent)',
          def: 'A per-company list of every document already sent from Marketing — filename, contact, rep and date/time.',
          where: 'Marketing, the Send dialog’s history view for a company.', link: { href: '../marketing/', label: 'Open Marketing' },
          why: 'Know what a company has already received before sending something again.',
          steps: ['Open the Send dialog and search for the company.', 'Its send history shows underneath, newest first.'],
          notes: ['History keeps the filename, company and contact as they were at send time, so it still reads correctly even if that document is later renamed or deleted.'],
          added: '2026-11-12', updated: '2026-11-12', kw: ['history', 'sent', 'log', 'tracking'] }
      ]
    },
    {
      id: 'proposals', title: 'Proposal Creator',
      intro: 'Turn a ConnectWise Sell quote and whatever context you have into a branded customer proposal, written by Clyde, with a value statement for every product, product pictures and a program explanation.',
      articles: [
        { id: 'proposal-creator', title: 'Create a proposal',
          def: 'Pick Custom Solution or PeopleFirst Solution, give Clyde your sources (Sell quote export, spreadsheets, PDFs, Word documents, pasted notes, web links), tell it what you want, and it writes the proposal in CodeBlue\u2019s branding.',
          where: 'Proposal Creator in the left-hand menu.', link: { href: '../proposals/', label: 'Open Proposal Creator' },
          why: 'Quotes out of ConnectWise Sell are part numbers and prices. Customers buy outcomes: this explains what each item does for them and what the program includes, in a polished, on-brand document.',
          steps: ['Click New proposal, choose Custom Solution or PeopleFirst Solution and enter the customer.', 'Drop in your Sell quote export (Excel or PDF) and any spec sheets, notes or emails. Paste text or add product web links too.', 'Optionally add a note on a source, e.g. \u201cthis is the Sell quote, use these prices.\u201d', 'Under Direction & style, tell Clyde who it\u2019s for and what matters, then pick tone, length, pricing display and sections.', 'Click Write proposal. It takes about a minute; you can keep working or leave and come back.'],
          notes: ['Clyde copies part numbers, quantities and prices from your sources exactly and never estimates. Anything it can\u2019t find shows as Price needed and is listed in Clyde\u2019s notes.', 'Cost and margin columns in a Sell export are never used or shown.', 'Clyde only says what CodeBlue\u2019s approved company facts and PeopleFirst program copy allow, so it won\u2019t invent certifications, guarantees or response times.', 'Accepted files: PDF, .docx, .xlsx, .pptx, .csv, .txt and pictures, up to 25 MB each. Save older .doc/.xls files as .docx/.xlsx first.', 'Some websites block automated reading. If a link adds little, save the page as a PDF and upload it.'],
          added: '2026-12-11', updated: '2026-12-11', kw: ['proposal', 'quote', 'sell', 'connectwise sell', 'cpq', 'peoplefirst', 'custom solution', 'value statement', 'ai', 'clyde'] },
        { id: 'proposal-edit', title: 'Edit, revise and export a proposal',
          def: 'Click any text in the proposal to change it, ask Clyde for a revision in plain words, step back to an earlier version, and export to PDF, Word or a web page.',
          where: 'Proposal Creator, an open proposal.', link: { href: '../proposals/', label: 'Open Proposal Creator' },
          why: 'You stay in control of every word and number before it goes to the customer.',
          steps: ['Click text in the preview to edit it; changes save automatically.', 'Click a quantity or price to change it; totals update.', 'Hover a product to change its picture or remove it.', 'Type a request in Ask Clyde for a change (e.g. \u201cadd a training phase\u201d) and click Revise.', 'Use Versions to go back to an earlier version.', 'Click Export PDF (or Word / Web page). For PDF, choose Save as PDF in the print window.'],
          notes: ['Switching between Custom Solution and PeopleFirst Solution changes the look right away; click Rewrite from scratch if you also want the wording rewritten for it.', 'Revise keeps your hand edits and prices unless you ask Clyde to change them. Rewrite from scratch replaces them (the old version stays under Versions).', 'Clyde\u2019s notes (yellow box) are for you only and never appear in the proposal.', 'The Word export opens in Word as a normal document; use Save As in Word to make it a .docx.', 'Proposals are shared: every signed-in rep can open and edit them. Use Mine to see only yours.'],
          added: '2026-12-11', updated: '2026-12-11', kw: ['edit', 'revise', 'refine', 'versions', 'export', 'pdf', 'word', 'html', 'print'] }
      ]
    }
  );
})();
