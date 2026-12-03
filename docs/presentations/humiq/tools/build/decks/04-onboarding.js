// Deck 4 — Client onboarding and implementation playbook (highest priority).
// Screens: a fictional customer, Northwind Retail Pvt Ltd, provisioned and configured from an empty tenant on the
// training database (tools/capture/90-onboarding-*.mjs), plus tenant configuration screens from the Demo tenant.
'use strict';
const common = require('./common');
const { STAGES } = require('../stages');

module.exports = (lib) => {
    const { Deck, has } = lib;
    const d = new Deck({
        num: 4, file: '04-HumIQ-Client-Onboarding-and-Implementation-Playbook.pptx', short: 'Client onboarding playbook',
        title: 'Client Onboarding and Implementation Playbook',
        subtitle: 'How Markedge takes a new corporate customer from kickoff to an operating HumIQ tenant, stage by stage, on the real screens.',
        audience: 'Markedge implementation specialists, the customer\'s implementation team, and Markedge platform operators',
    });
    const st = (id) => STAGES.find((s) => s.id === id);
    const C = (n) => `client-onboarding/${n}`;
    const shot = (name, o) => { if (has(name)) d.shot({ img: name, ...o }); else lib.WARN.push(`deck 4: missing ${name}`); };
    const wide = (name, o) => { if (has(name)) d.wide({ img: name, ...o }); else lib.WARN.push(`deck 4: missing ${name}`); };
    const cmp = (o) => { if (has(o.left.img) && has(o.right.img)) d.compare(o); else lib.WARN.push(`deck 4: missing ${o.left.img} / ${o.right.img}`); };
    const NW = 'Executed on the training database on 1 Dec 2026 (a fresh fictional seed): tenant "Northwind Retail Pvt Ltd" (fictional, Karnataka / Bengaluru) provisioned by the platform operator and configured by its first administrator, Farah Khan (fictional).';

    d.cover({ shot: C('90-onb-31-designer-tree'), notes: `SAY: This is the playbook for taking a new customer live on HumIQ. Every screen was produced by doing the work in a fresh tenant for a fictional customer, Northwind Retail.\nEVIDENCE: ${NW}\nAUDIENCE: Markedge implementation specialists and the customer's implementation team. Operator steps are for Markedge platform operators only.` });
    d.statusLegend();
    common.statusDetailed(d, 'Release status');
    common.environment(d, 'About this training', 'hcm_training_showcase: the fictional Demo Group plus a fictional customer, Northwind Retail, provisioned and configured from empty during this training.');
    d.numbered({
        title: 'What you will be able to do', eyebrow: 'Learning objectives',
        items: [
            ['Separate the two administrator roles', 'Markedge platform operator versus the customer\'s tenant administrator'],
            ['Provision and hand over a tenant', 'operator workflow, invitation, first sign-in'],
            ['Build the organisation', 'company, legal entity, establishment, location, units, job architecture'],
            ['Load people safely', 'hire wizard, duplicate check, reporting lines, employee import'],
            ['Configure policies and payroll inputs', 'attendance, leave, pay, statutory, workflows, security'],
            ['Validate, test and go live', 'reconciliation, UAT, access checks, go/no-go, handover'],
        ],
        notes: 'SAY: The order of the stages matters: structure before people, people before policies, everything before UAT.\nRESOURCES: supporting/HumIQ-Customer-Implementation-Checklist.xlsx (one row per stage) and supporting/HumIQ-Go-Live-Handover-Checklist.xlsx.',
    });
    cmp({ title: 'Two administrators, two different jobs', eyebrow: 'Roles',
        left: { label: 'Markedge platform operator', img: C('90-onb-01-platform-home'), callouts: false, caption: 'Signs in with MFA, works outside any tenant: creates tenants, watches platform health. Never configures the customer\'s HR data.' },
        right: { label: 'Customer tenant administrator', img: C('90-onb-12-empty-tenant-home'), callouts: false, caption: 'Invited by the operator; configures the organisation, people, policies and access inside one tenant.' },
        notes: `SAY: The operator console and the customer's tenant are the same application, but different accounts with different permissions. Operators enter a tenant only explicitly, and every action is audited.\nEVIDENCE: ${NW}` });
    const tone = (m) => (m.startsWith('Blocked') ? 'bad' : m.startsWith('Manual') ? 'manual' : m.startsWith('Operator') ? 'op' : m.startsWith('Automated') ? 'auto' : null);
    const phases = [['Plan', [1]], ['Provision', [2, 3]], ['Structure', [4, 5, 6, 7, 8]], ['People data', [9, 10, 11, 12, 13]], ['Policies and pay', [14, 15, 16, 17, 18, 19, 20]], ['Validate', [21, 22, 23, 24, 25]], ['Go live', [26, 27, 28]]];
    d.phaseMap({ title: '28 stages in seven phases', eyebrow: 'The journey',
        phases: phases.slice(0, 4).map(([name, ids]) => ({ name, items: ids.map((i) => [`${i}. ${st(i).name}`, tone(st(i).mode)]) })),
        caption: 'Light blue = configured in HumIQ · lilac = Markedge operator action · green = automated · grey = manual, outside HumIQ · red = blocked.',
        notes: 'SAY: This slide and the next show all 28 stages. Red stages cannot be completed today: statutory verification (no rule version verified yet) and go-live approval (release gate NO-GO). Data import works once the platform operator switches it on for the organisation.' });
    d.phaseMap({ title: '28 stages in seven phases (continued)', eyebrow: 'The journey',
        phases: phases.slice(4).map(([name, ids]) => ({ name, items: ids.map((i) => [`${i}. ${st(i).name}`, tone(st(i).mode)]) })),
        caption: 'Every stage has a card in this deck with: responsible party, inputs, navigation, what to configure, expected outcome, verification, evidence, common errors, dependencies and acceptance criteria.' });

    // ---- Phase 1: Plan
    d.section(1, 'Plan', 'Agree scope, data owners and the timeline before anything is configured.');
    d.stageCard(st(1));
    d.cards({ title: 'Ask the customer for these before kickoff', eyebrow: 'Stage 1 · Discovery',
        cards: [
            { head: 'Organisation', body: 'Companies and legal employers, registered establishments, sites, business units, departments, teams, cost centres.' },
            { head: 'Jobs and people', body: 'Designations, levels, grades, employment types; the employee master with managers; who the HR, payroll and IT owners are.' },
            { head: 'Policies', body: 'Leave types and rules, shifts and weekly patterns, holiday lists per location, approval chains, notification needs.' },
            { head: 'Pay and statutory', body: 'Salary components and structures, registrations (PF, ESI, PT, LWF, TAN). Decide in writing whether payroll is in scope while rules are unverified.', tone: 'warn' },
            { head: 'Access', body: 'Who administers, who approves, which HR users cover which companies; MFA and SSO (OIDC) decisions; whether Markedge should switch on employee import.' },
            { head: 'Integrations', body: 'Attendance devices, identity provider, API/SCIM consumers, webhooks. Recruitment systems connect only through the Integration Hub.' },
        ],
        notes: 'SAY: Collect personal data through the customer\'s secure channel, never by e-mail.\nAVOID: committing to a payroll go-live date: statutory verification is a release gate (no rule version verified yet).' });

    // ---- Phase 2: Provision
    d.section(2, 'Provision', 'A Markedge operator creates the tenant; the customer\'s first administrator activates it.');
    d.stageCard(st(2));
    shot(C('90-onb-02-tenants-list'), { title: 'The operator\'s Tenants list', eyebrow: 'Stage 2 · Provisioning',
        steps: ['New tenant starts provisioning.', 'Enter works inside a tenant (audited).', 'Suspend blocks a tenant\'s sign-ins.'],
        result: 'Admin › Platform › Tenants lists every tenant with slug, status, country and users.',
        notes: `SAY: Only platform operators see this page. Operators must use an authenticator app (MFA) to get here.\nEVIDENCE: ${NW}` });
    shot(C('90-onb-03-new-tenant-form'), { title: 'Create the tenant: 1 Tenant', eyebrow: 'Stage 2 · Provisioning',
        steps: ['Tier (shared infrastructure).', 'Data region (metadata today).', 'Name of the customer.', 'Slug: unique; suggested from the name.'],
        result: 'Four steps: Tenant, Locale defaults, First administrator, Review. Nothing is created until Create tenant on the Review step.',
        notes: `OBSERVE: Northwind Retail Pvt Ltd; locale defaults IN, Asia/Kolkata, en, INR on step 2. Check the slug (northwind-retail-pvt-ltd) before you go on.\nSAY: Tier and region are recorded but do not route data to a separate database today (deferred).\nEVIDENCE: ${NW}` });
    shot(C('90-onb-03b-first-administrator'), { title: 'Create the tenant: 3 First administrator', eyebrow: 'Stage 2 · Provisioning',
        steps: ['Name.', 'Work e-mail.'],
        result: 'Provisioned as Tenant Super Admin together with the system roles, default features and settings. They receive an invitation e-mail and choose their own password; operators never see it.' });
    shot(C('90-onb-03c-new-tenant-review'), { title: 'Create the tenant: 4 Review', eyebrow: 'Stage 2 · Provisioning', crop: { x: 380, y: 1100, w: 1780, h: 1000 },
        steps: ['Reason for change (audited).', 'Create tenant.'],
        result: 'Every value listed by step with Edit: tenant, locale defaults, first administrator. Create tenant provisions the organisation and invites Farah Khan ("Created").' });
    cmp({ title: 'Duplicates are refused; the new tenant appears', eyebrow: 'Stage 2 · Provisioning',
        left: { label: 'Same slug again', tone: 'bad', img: C('90-onb-04-duplicate-tenant-refused'), crop: { x: 820, y: 360, w: 1300, h: 780 }, caption: '"northwind-retail-pvt-ltd is already used by Northwind Retail Pvt Ltd. Choose another slug." The wizard stays on step 1; nothing is created.' },
        right: { label: 'Tenants list', tone: 'good', img: C('90-onb-05-tenants-with-northwind'), callouts: ['2'], caption: 'Northwind Retail is Active with 1 user (the invited administrator). Send invitation re-sends the e-mail.' },
        notes: 'SAY: One e-mail address can belong to only one organisation (owner decision D-17 is still open). Use the customer administrator\'s company address.' });
    shot(C('90-onb-06-tenant-edit'), { title: 'Operator-only tenant settings', eyebrow: 'Stage 2 · Provisioning',
        steps: ['Status is read-only here.', 'Lifecycle changes use Suspend / Reactivate on the list.', 'Tier and region metadata.'],
        result: 'Every save asks for a reason and is listed in the tenant\'s History.' });
    d.stageCard(st(3));
    shot(C('90-onb-07-invitation-email'), { title: 'The invitation e-mail', eyebrow: 'Stage 3 · Activation', source: 'E-mail sent by HumIQ, rendered from the outgoing message (link removed). Not an application screen.',
        steps: ['Accept the invitation opens the activation page.', 'The link works once and expires (here on Fri, 4 Dec 2026: 72 hours).'],
        result: 'Shown here: the outgoing message rendered in a browser, link removed. Subject "You have been invited to Northwind Retail Pvt Ltd on HumIQ"; signed HumIQ. Set the production sender name and domain at hosting.',
        notes: 'NOTE: This is the e-mail HumIQ sent, rendered from the training server\'s mail log; it is not an application screen.\nACTION FOR MARKEDGE: production mail configuration (sender name, domain) is part of hosting readiness.' });
    cmp({ title: 'Activate the account', eyebrow: 'Stage 3 · Activation',
        left: { label: 'Accept your invitation', img: C('90-onb-08-accept-invitation'), callouts: ['1', '2', '3'], caption: 'Choose a password, confirm it, then Activate my account.' },
        right: { label: 'Password rules', tone: 'bad', img: C('90-onb-09-password-rules'), callouts: ['1'], caption: '"The password field must be at least 8 characters." The account stays invited until a valid password is set.' } });
    cmp({ title: 'Ready to sign in; the link cannot be reused', eyebrow: 'Stage 3 · Activation',
        left: { label: 'After activation', tone: 'good', img: C('90-onb-10-first-sign-in-home'), caption: '"Your account is ready. Sign in with your new password." on the HumIQ sign-in page.' },
        right: { label: 'Same link opened again', tone: 'bad', img: C('90-onb-11-invitation-used'), callouts: false, caption: '"This invitation link is invalid or has expired. Ask your administrator to send a new one."' },
        notes: 'SUPPORT: if a customer reports an expired link, the operator uses Send invitation on the Tenants list (stage 2).' });
    shot(C('90-onb-12-empty-tenant-home'), { title: 'First sign-in: an empty tenant', eyebrow: 'Stage 3 · Activation',
        steps: ['Open Admin Centre: the administrator\'s starting point.', '2 governance items need attention (MFA not required; people approve or edit across the whole tenant).', 'At a glance.'],
        result: 'The tenant comes with system roles, default settings, starter policies and seeded reference lists, but no organisation or people.',
        notes: 'SAY: Act on the governance items before inviting anyone else: require MFA (stage 20) and plan HR scope (stage 12).' });

    // ---- Phase 3: Structure
    d.section(3, 'Structure', 'Build the organisation the people will sit in: companies, legal employers, sites, units and jobs.');
    shot(C('90-onb-13-admin-centre'), { title: 'Admin Centre: every module by area', eyebrow: 'Where configuration lives',
        steps: ['Organisation and positions.', 'Access and security.'], result: 'Admin › All modules: 308 screens in 10 areas. "What do you want to manage?" finds a setting in plain words.' });
    shot(C('90-onb-14-configuration-finder'), { title: 'Not sure where a setting is? Ask the finder', eyebrow: 'Where configuration lives',
        steps: ['Organisation structure.', 'Statutory compliance.', 'Access and security.'], result: 'Admin › Setup › What do you want to configure? groups set-up screens and individual settings by topic, with a search box.' });
    d.stageCard(st(4));
    for (const [n, f, title, stp, res] of [
        [4, '90-onb-15-companies-empty', 'An empty Companies list', ['Start here: New company.'], 'A new tenant has no company yet.'],
        [4, '90-onb-16-new-company', 'Create the company: 1 Identity', ['Name.', 'Code.', 'Legal name.', 'Next.'], 'Five steps: Identity, Contact and brand, Locale, Effective dates, Review.'],
        [4, '90-onb-16b-new-company-locale', 'Create the company: 3 Locale', ['State (required).', 'City (required).'], 'Northwind Retail: Karnataka, Bengaluru. State and city decide the state-wise statutory rules later.'],
        [4, '90-onb-17-company-saved', 'Company saved', ['The new company with its code and effective date.'], 'Northwind Retail (NWR), effective 01 Apr 2026.'],
    ]) shot(C(f), { title, eyebrow: `Stage ${n} · Company`, steps: stp, result: res });
    d.stageCard(st(5));
    shot(C('90-onb-18-new-legal-entity'), { title: 'Add a further legal employer (only if needed)', eyebrow: 'Stage 5 · Legal entity', steps: [], result: 'Four steps: Legal entity, Registration, Status and dates, Review. Creating the company already created a primary legal entity; add another only for an additional legal employer. Codes are checked as you type (here NWR-LE is already used).' });
    shot(C('90-onb-19-legal-entity-saved'), { title: 'Legal entities listed', eyebrow: 'Stage 5 · Legal entity', steps: ['The legal entity with its company and status.'], result: 'The training run shows the automatic primary entity and one added by hand (the establishment that follows hangs off the added one). For a single employer, complete the automatic entity instead.' });
    d.stageCard(st(6));
    shot(C('90-onb-20-new-establishment'), { title: 'Add a registered establishment', eyebrow: 'Stage 6 · Establishments', steps: [], result: 'Five steps: Establishment, Law and industry, Address, Status and dates, Review. Its state drives state-level rules (professional tax, labour welfare fund). A principal establishment already exists for the company.' });
    shot(C('90-onb-21-establishment-saved'), { title: 'Establishment listed', eyebrow: 'Stage 6 · Establishments', steps: ['Bengaluru head office under the legal entity.'], result: 'Statutory profiles attach to establishments (stage 17).' });
    shot(C('90-onb-22-new-location'), { title: 'Add the physical location', eyebrow: 'Stage 6 · Locations', steps: [], result: 'Five steps: Details, Links, Effective dates, Applies to, Review. There is no Company field: the Applies to step decides which companies use the location.' });
    shot(C('90-onb-23-location-saved'), { title: 'Location listed', eyebrow: 'Stage 6 · Locations', steps: ['Bengaluru HQ (BLR), an office in Bengaluru.'], result: 'Used in the hire wizard and in holiday and schedule rules. Known limit: a location cannot be linked to an establishment on screen (F10).' });
    d.stageCard(st(7));
    shot(C('90-onb-24-new-business-unit'), { title: 'Create a business unit', eyebrow: 'Stage 7 · Structure', steps: ['Name.', 'Code.', 'Next.'], result: 'Retail Operations: the parent of the store departments. No Company field: the Applies to step decides.' });
    shot(C('90-onb-25-new-department'), { title: 'Create organisation units', eyebrow: 'Stage 7 · Structure', steps: ['Name.', 'Code.', 'Next.'], result: 'Five steps: Details, Links, Effective dates, Applies to, Review. Units are effective-dated; their place in the hierarchy is set in the Organisation Designer.' });
    shot(C('90-onb-26-departments'), { title: 'Departments listed', eyebrow: 'Stage 7 · Structure', steps: ['Store Operations and People & Culture with their dates.'], result: 'Business units, divisions, teams, cost and profit centres follow the same pattern.' });
    shot(C('90-onb-29-designer-add-root'), { title: 'Organisation Designer: add the root', eyebrow: 'Stage 7 · Structure', steps: ['Unit type: Company.', 'Place an existing unit: Northwind Retail (NWR).'], result: 'The tree starts from the company. The reason is asked on the Review step.' });
    shot(C('90-onb-30-designer-add-child'), { title: 'Add units under their parents', eyebrow: 'Stage 7 · Structure', steps: ['Unit type: Business Unit.', 'Existing unit: Retail Operations (RETAIL).'], result: 'Two steps: Details, then Review with the reason ("Unit added"). Each placement is recorded in the audit trail.' });
    cmp({ title: 'Check the tree and the chart', eyebrow: 'Stage 7 · Structure',
        left: { label: 'Tree', img: C('90-onb-31-designer-tree'), callouts: ['1', '2'], caption: 'Company → business unit → department → team. Each node: Add child, Rename, Move, Deactivate, Remove from tree.' },
        right: { label: 'Chart', img: C('90-onb-32-designer-chart'), callouts: false, caption: 'The same structure as a chart. The Org map adds people once they are hired.' } });
    d.stageCard(st(8));
    shot(C('90-onb-33-seeded-employment-types'), { title: 'Start from the seeded reference lists', eyebrow: 'Stage 8 · Job architecture', steps: ['Seeded value.', 'Add your own.'], result: 'Employment types, categories, work modes and levels L1–L6 are seeded; designations, grades and job families start empty.' });
    shot(C('90-onb-34-new-designation'), { title: 'Add designations', eyebrow: 'Stage 8 · Job architecture', steps: ['Name (here Store Manager).', 'Code: checked as you type ("Available").', 'Status.', 'Next: Links (the level), Role profile, Effective dates, Applies to, Review.'], result: 'Step 1 of 6, Details, with an optional description. Designations carry the job attributes used on hire.' });
    shot(C('90-onb-35-designations'), { title: 'Designations listed', eyebrow: 'Stage 8 · Job architecture', steps: ['Store Manager (L4), Retail Associate (L2), HR Executive (L3).'], result: 'These appear in the hire wizard\'s Position step.' });
    shot(C('90-onb-36-new-position'), { title: 'Positions (optional)', eyebrow: 'Stage 8 · Positions', steps: ['Code.', 'Title.', 'Next.'], result: 'Five steps; grade, seats and FTE per seat come on the later steps. A whole-number FTE such as 1 is accepted. The position starts as a draft.' });
    shot(C('90-onb-37-positions'), { title: 'Draft position listed', eyebrow: 'Stage 8 · Positions', steps: ['POS-SM-01, Store Manager, Bengaluru HQ: 1 seat, FTE 1.00, Draft.'], result: '"Position POS-SM-01 created as a draft". It is proposed, approved and opened before it is filled. Use positions when the customer manages headcount by seat; otherwise skip.' });

    // ---- Phase 4: People data
    d.section(4, 'People data', 'Prepare the data, load people once, set managers, invite users with the right reach.');
    d.stageCard(st(9));
    d.stageCard(st(10));
    shot(C('90-onb-91-import-upload'), { title: 'Employee import: upload the file', eyebrow: 'Stage 10 · Data load', steps: [], result: 'The CSV and what it is for: add new employees, update existing ones, or both. The import then goes Inspect → Map columns → Validate → Approve → Run; nothing is written until it runs.',
        notes: 'BEFORE YOU START: employee import is a per-organisation switch (employee.import_export), off by default. The Markedge platform operator switches it on, with a reason, when a data migration is agreed with the customer. Without it, Employee imports is "not available".\nFILE: start from Download sample file; Company is a required column; use names, not codes.' });
    cmp({ title: 'Inspect, then map the columns', eyebrow: 'Stage 10 · Data load',
        left: { label: 'Inspected', img: C('90-onb-92a-import-inspected'), caption: '"2 row(s) staged; 7 column(s) mapped automatically"; status Inspected.' },
        right: { label: 'Map columns', img: C('90-onb-92-import-map-columns'), caption: 'Choose the HumIQ field for each column; fields marked * are required (first name, last name, joining date, company).' } });
    cmp({ title: 'Mapped, then validated', eyebrow: 'Stage 10 · Data load',
        left: { label: 'Mapped', tone: 'good', img: C('90-onb-93-import-mapped'), caption: '"Mapping saved"; the next step is Validate rows.' },
        right: { label: 'Validated', tone: 'good', img: C('90-onb-94-import-validated'), caption: '"2 valid, 0 with errors, 0 to review". Fix any row with errors in the file and upload again.' } });
    cmp({ title: 'Approved, then run', eyebrow: 'Stage 10 · Data load',
        left: { label: 'Approved', tone: 'good', img: C('90-onb-95-import-approved'), caption: '"Import approved" under the organisation\'s approval rule; next: Run import.' },
        right: { label: 'Run', tone: 'good', img: C('90-onb-96-import-run'), caption: '"Created 2, updated 0, skipped 0, failed 0". Reconcile the counts with the source file (stage 22).' } });
    d.stageCard(st(11));
    shot(C('90-onb-38-hire-person'), { title: 'Hire employee: 1 Person', eyebrow: 'Stage 10–11 · Hire wizard', steps: ['The steps down the left (11 here, from Person to Review).', 'Name.', 'Personal e-mail.'], result: 'The person is checked against existing people before you continue.' });
    shot(C('90-onb-45-duplicate-person'), { title: 'Duplicate check before anything is created', eyebrow: 'Stage 11 · Person matching', steps: ['"This person already exists: Ishita Sen (EMP00002), same personal email, name and date of birth."', 'Re-use the existing person.'], result: 'Definite matches are refused; possible matches are warned. Someone who worked here before comes back through "Rehire / reactivate" on their Employee 360.' });
    shot(C('90-onb-39-hire-employment'), { title: 'Hire employee: 3 Employment', eyebrow: 'Stage 10 · Hire wizard', steps: ['Company (required here).', 'Joining date.', 'Work e-mail.'], result: 'The employee code is generated when left blank.' });
    shot(C('90-onb-40-hire-position'), { title: 'Hire employee: 4 Position', eyebrow: 'Stage 10 · Hire wizard', steps: ['Department.', 'Designation.', 'Level.'], result: 'Values come from the structure built in stages 4–8.' });
    shot(C('90-onb-41-hire-manager'), { title: 'Hire employee: 5 Manager', eyebrow: 'Stage 10 · Hire wizard', steps: ['Line manager (none for the first hire).'], result: 'Address, Family, Bank, Previous employment and Sign-in are optional; then Review.' });
    shot(C('90-onb-42-hire-review'), { title: 'Hire employee: Review', eyebrow: 'Stage 10 · Hire wizard', steps: [['·', 'Every detail listed by step, with Edit.'], [1, 'Create employee (at the end of the page).']], result: 'Nothing is saved until Create employee.' });
    shot(C('90-onb-43-hire-created'), { title: 'Employee hired', eyebrow: 'Stage 10 · Hire wizard', steps: ['Confirmation.', 'Next steps: Open the Employee 360, Go to the employee list, Add another employee, Start onboarding, Complete employee details, Documents.'], result: 'Vivek Rao (EMP00001): Hired · Probation. Left for later lists the steps skipped in the wizard (statutory identifiers, government ID…).' });
    d.stageCard(st(12));
    shot(C('90-onb-54-roles'), { title: 'Roles: 16 system roles arrive with the tenant', eyebrow: 'Stage 12 · Access', steps: ['A system role with its permission and user counts.', 'New role (custom roles).'], result: '16 roles over two pages, from Account Owner to Tenant Super Admin. Only a Tenant Super Admin edits role permissions.' });
    shot(C('90-onb-55-role-permissions'), { title: 'What a role may do', eyebrow: 'Stage 12 · Access', steps: [], result: 'Edit HR Executive, four steps: Role, Permissions (keys grouped by module), Pages in My space, Review. Changes are audited with the keys granted and removed.' });
    shot(C('90-onb-56-new-user'), { title: 'Invite a user with a role and a scope', eyebrow: 'Stage 12 · Access', steps: ['Access scope: company (Northwind Retail).', 'Next: Review, then Create user.'], result: 'Four steps: Account (name, e-mail, country, time zone), Roles (here HR Executive), Access scope, Review. Leave the scope empty for the whole tenant.' });
    cmp({ title: 'New user: Roles and Review (Demo tenant)', eyebrow: 'Stage 12 · Access',
        left: { label: 'Step 2: Roles', img: C('85-acc-02-new-user-form'), caption: 'Tenant-wide role assignments (here Auditor). A role can be given only by someone who holds all its permissions.' },
        right: { label: 'Step 4: Review', img: C('85-acc-03-new-user-review'), caption: 'Every detail listed by step with Edit (account, roles, access scope); nothing is saved until Create user.' },
        notes: 'SOURCE: the same New user page in the Demo Group tenant (Kavya Menon, Tenant HR Admin), captured 1 Dec 2026.' });
    cmp({ title: 'Invited, then listed', eyebrow: 'Stage 12 · Access',
        left: { label: 'After Create user', tone: 'good', img: C('90-onb-57-user-created'), caption: '"User invited. They will receive an e-mail with a temporary password and choose their own when they sign in." Rohit Menon is Invited.' },
        right: { label: 'Users', img: C('90-onb-58-users'), caption: 'Later: Farah Khan (Tenant Super Admin, Active) and two invited users, among them Rohit Menon (HR Executive).' } });
    cmp({ title: 'Check what the role really sees', eyebrow: 'Stage 12 · Access',
        left: { label: 'HR Executive Home', img: C('90-onb-59-hr-executive-home'), callouts: false, caption: 'A narrower menu than the administrator; Home shows people operations.' },
        right: { label: 'Roles, as an HR Executive', tone: 'bad', img: C('90-onb-60-hr-executive-roles-denied'), callouts: false, caption: 'Refused: the HR Executive role does not include role.view.' },
        notes: 'SAY: Always test access by signing in as each role (with test accounts in UAT), not only as the super administrator.' });
    d.stageCard(st(13));
    shot(C('90-onb-44-hire-with-manager'), { title: 'Set the manager at hire', eyebrow: 'Stage 13 · Reporting lines', steps: ['Line manager: Vivek Rao.'], result: 'Only employed people (joined, probation, confirmed…) are offered as line managers. Vivek was hired straight into probation, so Ishita Sen gets him as her manager in the wizard. Functional manager and HR business partner are optional.' });
    cmp({ title: 'Change a reporting line later (Demo tenant)', eyebrow: 'Stage 13 · Reporting lines',
        left: { label: 'Change manager: 2 Change', img: 'hr-admin/50-chg-06-manager-change', caption: 'Employee 360 › Action › Change manager: the new line manager and the date it takes effect.' },
        right: { label: 'Change manager: 3 Review', img: 'hr-admin/50-chg-07-manager-review', caption: 'Before → After (Amit Verma → Ravi Kumar), the reason, then Confirm reporting change.' },
        notes: 'SOURCE: Demo Group (fictional), captured 1 Dec 2026; Deck 3 shows all three steps. Use it when a manager was not known at hire or changes later.' });
    cmp({ title: 'Verify: org map and directory', eyebrow: 'Stage 13 · Reporting lines',
        left: { label: 'Org map', img: C('90-onb-52-org-map-with-people'), callouts: ['1'], caption: 'Vivek Rao with Ishita Sen reporting to him; Rohit Menon in People & Culture.' },
        right: { label: 'Directory', img: C('90-onb-53-directory'), callouts: false, caption: 'The three Northwind employees with role, department, location (Bengaluru HQ) and manager, all in Probation.' } });

    // ---- Phases 5–7 are appended by 04-onboarding-part2.js once the remaining captures exist.
    require('./onboarding-part2')(d, lib, { st, C, shot, wide, cmp, NW });
    return d;
};
