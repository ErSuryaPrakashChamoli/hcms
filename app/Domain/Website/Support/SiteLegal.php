<?php

namespace App\Domain\Website\Support;

use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * The public website's legal pages (owner, 2026-11-29): Terms & Conditions at /terms-and-conditions and the Privacy
 * Policy at /privacy-policy, as ordinary CMS pages made of one "Legal document" block (blocks/legal.blade.php), so
 * operators edit, version and publish them like every other page.
 *
 * The facts the texts depend on (the company's legal name, registered office, Grievance Officer, contact e-mails,
 * hosting location, the city for disputes) live once in the document's `legal` section (Website → Legal details) and
 * are filled into the text at render time through {tokens}, so a fact changes in one place for both pages. A fact
 * that must be published but is not set yet shows as a visible "to be confirmed" marker, never as invented text.
 *
 * The texts were drafted against the law in force on 29 November 2026: the IT Act 2000 s.43A and the IT (Reasonable
 * Security Practices and Procedures and Sensitive Personal Data or Information) Rules 2011 (in force until DPDP Act
 * s.44(2) commences); the DPDP Act 2023 (G.S.R. 843(E): Board provisions from 13 Nov 2025, consent managers from
 * 13 Nov 2026, the remaining duties from 13 May 2027) and the DPDP Rules 2025 (G.S.R. 846(E)); the IT (Intermediary
 * Guidelines and Digital Media Ethics Code) Rules 2021 as a precaution; and the CERT-In Directions of 28 April 2022.
 * Every statement about the product describes what the code does. Review notes: docs/legal/legal-pages-review.md.
 * They are a draft for qualified Indian legal counsel to approve, not legal advice.
 */
final class SiteLegal
{
    public const TERMS = 'terms-and-conditions';

    public const PRIVACY = 'privacy-policy';

    /** The legal details the texts read (Website → Legal details), with their defaults. */
    public const DETAILS = [
        'company' => 'Markedge Technologies Private Limited',
        'cin' => '',
        'registered_office' => '',
        'city' => '',
        // From the company's own public website (markedgetechnologies.com/contact, read 29 Nov 2026).
        'office_address' => 'A-70, Office No. 301, Third Floor, Sector 2, Noida, Gautam Buddha Nagar, Uttar Pradesh 201301',
        'email' => 'connect@markedgetechnologies.com',
        'privacy_email' => '',
        'grievance_name' => '',
        'grievance_designation' => 'Grievance Officer',
        'grievance_email' => '',
        'grievance_phone' => '',
        'hosting' => '',
    ];

    /** Details the law requires the pages to publish (IT Rules 2011 r.5(9), DPDP Rules 2025 r.9), with their labels. */
    public const REQUIRED = [
        'company' => 'Company’s legal name',
        'registered_office' => 'Registered office address',
        'grievance_name' => 'Grievance Officer’s name',
    ];

    private const PENDING = '<mark class="ps-legal-pending">to be confirmed</mark>';

    /** @return list<array<string, mixed>> the two default pages */
    public static function pages(): array
    {
        return [self::termsPage(), self::privacyPage()];
    }

    /**
     * The legal details with blanks filled where a sensible fallback exists (e-mails fall back to each other, the
     * dispute city to a description of the registered office's city).
     *
     * @return array<string, string>
     */
    public static function details(SiteContent $site): array
    {
        $stored = $site->section('legal');
        $d = [];
        foreach (array_keys(self::DETAILS) as $key) {
            $d[$key] = trim((string) ($stored[$key] ?? ''));
        }
        $d['privacy_contact'] = $d['privacy_email'] ?: ($d['grievance_email'] ?: $d['email']);
        $d['grievance_contact'] = $d['grievance_email'] ?: ($d['privacy_email'] ?: $d['email']);

        return $d;
    }

    /** @return list<string> labels of required details that are not set (shown in the editor) */
    public static function missing(SiteContent $site): array
    {
        $d = self::details($site);
        $out = [];
        foreach (self::REQUIRED as $key => $label) {
            if ($d[$key] === '') {
                $out[] = $label;
            }
        }
        if ($d['grievance_contact'] === '') {
            $out[] = 'An e-mail address for privacy requests and grievances';
        }

        return $out;
    }

    /** The site path of a legal page when the site publishes it, else null (for links from the footer and forms). */
    public static function url(SiteContent $site, string $slug): ?string
    {
        return $site->page($slug) !== null ? '/'.$slug : null;
    }

    /** The {tokens} a legal text may use, as HTML (values escaped; e-mails become mailto links). */
    public static function tokens(SiteContent $site): array
    {
        $d = self::details($site);
        $mail = fn (string $address) => $address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL)
            ? '<a href="mailto:'.e($address).'">'.e($address).'</a>'
            : self::PENDING;

        return [
            'company' => $d['company'] !== '' ? e($d['company']) : self::PENDING,
            'site' => e($site->name()),
            'city' => $d['city'] !== '' ? e($d['city']) : 'the city in which our registered office is situated',
            'hosting' => $d['hosting'] !== '' ? e($d['hosting']) : 'with a third-party cloud infrastructure provider',
            'email' => $mail($d['email'] ?: $d['privacy_contact']),
            'privacy_email' => $mail($d['privacy_contact']),
            'grievance_email' => $mail($d['grievance_contact']),
        ];
    }

    /** A short line (the introduction, a summary point): {tokens} filled in, everything else escaped. */
    public static function inline(string $text, SiteContent $site): HtmlString
    {
        $tokens = self::tokens($site);
        $html = '';
        foreach ((array) preg_split('/(\{[a-z_]+\})/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
            $html .= preg_match('/^\{([a-z_]+)\}$/', (string) $part, $m) && isset($tokens[$m[1]]) ? $tokens[$m[1]] : e((string) $part);
        }

        return new HtmlString($html);
    }

    /** One legal text: {tokens} filled in, Markdown rendered safely (HTML typed in is shown as text), tables scroll. */
    public static function render(string $markdown, SiteContent $site): HtmlString
    {
        $tokens = self::tokens($site);
        $marked = preg_replace_callback('/\{([a-z_]+)\}/', fn (array $m) => isset($tokens[$m[1]]) ? "\u{F8F0}{$m[1]}\u{F8F1}" : $m[0], $markdown);
        $html = (string) Str::markdown((string) $marked, ['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 10]);
        $html = preg_replace_callback("/\u{F8F0}([a-z_]+)\u{F8F1}/u", fn (array $m) => $tokens[$m[1]] ?? '', $html);
        $html = str_replace(['<table>', '</table>'], ['<div class="ps-legal-table" role="region" aria-label="Table" tabindex="0"><table>', '</table></div>'], (string) $html);

        return new HtmlString($html);
    }

    /**
     * The company and Grievance Officer card shown under a section that asks for it, as label => HTML rows.
     *
     * @return array<string, string>
     */
    public static function card(SiteContent $site): array
    {
        $d = self::details($site);
        $tokens = self::tokens($site);
        $rows = ['Company' => $tokens['company']];
        if ($d['cin'] !== '') {
            $rows['CIN'] = e($d['cin']);
        }
        $rows['Registered office'] = $d['registered_office'] !== '' ? nl2br(e($d['registered_office'])) : self::PENDING;
        if ($d['office_address'] !== '' && $d['office_address'] !== $d['registered_office']) {
            $rows['Office'] = nl2br(e($d['office_address']));
        }
        if ($d['email'] !== '') {
            $rows['General enquiries'] = $tokens['email'];
        }
        $officer = $d['grievance_name'] !== '' ? '<strong>'.e($d['grievance_name']).'</strong>' : self::PENDING;
        $rows[$d['grievance_designation'] ?: 'Grievance Officer'] = $officer;
        $rows['Grievances and privacy requests'] = $tokens['grievance_email'];
        if ($d['privacy_email'] !== '' && $d['privacy_email'] !== $d['grievance_contact']) {
            $rows['Privacy e-mail'] = $tokens['privacy_email'];
        }
        if ($d['grievance_phone'] !== '') {
            $rows['Phone'] = '<a href="tel:'.e(preg_replace('/[^0-9+]/', '', $d['grievance_phone'])).'">'.e($d['grievance_phone']).'</a>';
        }

        return $rows;
    }

    /** A section's anchor: its own, else made from its heading; unique within the document. */
    public static function anchors(array $sections): array
    {
        $seen = [];
        $out = [];
        foreach ($sections as $i => $section) {
            $base = Str::slug((string) (($section['anchor'] ?? '') ?: ($section['heading'] ?? ''))) ?: 'section-'.($i + 1);
            $anchor = $base;
            for ($n = 2; isset($seen[$anchor]); $n++) {
                $anchor = $base.'-'.$n;
            }
            $seen[$anchor] = true;
            $out[$i] = $anchor;
        }

        return $out;
    }

    // ------------------------------------------------------------------ Default texts

    /** @param list<array{0: string, 1: string, 2: string, 3?: bool}> $sections [heading, anchor, body, card] */
    private static function document(string $slug, string $title, string $intro, array $summary, array $sections, string $seoDescription): array
    {
        return SiteDefaults::page($slug, $title, [
            SiteDefaults::block('legal', [
                'eyebrow' => 'Legal',
                'title' => $title,
                'intro' => $intro,
                'version' => '2026.1',
                'effective' => '',
                'updated' => '2026-11-29',
                'summary' => array_map(fn (string $text) => ['text' => $text], $summary),
                'sections' => array_map(fn (array $s) => ['heading' => $s[0], 'anchor' => $s[1], 'body' => trim($s[2]), 'card' => (bool) ($s[3] ?? false)], $sections),
            ]),
        ], '', $seoDescription);
    }

    private static function termsPage(): array
    {
        return self::document(self::TERMS, 'Terms & Conditions',
            'These terms govern the use of {site}, the HR, payroll and people operations platform provided by {company}, and of this website. Please read them carefully.',
            [
                '{site} is a business service: an organisation subscribes, and its people use it under that organisation’s account.',
                'Your order form sets the plan, price and term; these terms cover everything else.',
                'Your organisation owns its data. We process it only to provide the service, on its instructions.',
                'Payroll and statutory results depend on the data and settings you give us: check them before you rely on them.',
                'Indian law applies, and disputes go to arbitration at {city}.',
            ],
            [
                ['Introduction and acceptance', 'acceptance', <<<'MD'
These Terms & Conditions ("**Terms**") form a legally binding agreement between {company} ("**Markedge**", "**we**", "**us**" or "**our**") and the person or organisation that uses {site} or this website.

- **Organisations.** If you accept these Terms for an organisation, you confirm that you have authority to bind it, and "you" and "**Customer**" mean that organisation. You accept them by signing or accepting an Order Form that refers to them, by completing online sign-up, or by using the Services.
- **Users.** If your employer or another organisation has given you access, you use the Services under that organisation's agreement with us. You must also follow the parts of these Terms that apply to Users, in particular [Responsibilities of Users](#user-responsibilities) and [Acceptable use](#acceptable-use).
- **Website visitors.** By using this website, including its free tools, you accept the parts of these Terms that apply to the website ([Using this website and the free tools](#website)).

If you do not agree to these Terms, do not use the Services or the website. These Terms are an electronic record under the Information Technology Act, 2000 and the rules made under it. They are valid without a physical or digital signature (section 10A of that Act).
MD],
                ['Definitions', 'definitions', <<<'MD'
In these Terms:

- "**Applicable Law**" means every law, rule, regulation, notification and binding order that applies to a party, including the Information Technology Act, 2000, the Digital Personal Data Protection Act, 2023 ("**DPDP Act**") and the rules made under them, as each comes into force.
- "**Customer Data**" means all data, including Personal Data, that the Customer, its Users or its systems enter into, upload to or create in the Services. Examples are employee records, attendance, leave, salary, payroll and bank details, statutory identifiers and documents.
- "**Data Fiduciary**", "**Data Processor**", "**Data Principal**" and "**Personal Data**" have the meanings given in the DPDP Act.
- "**Documentation**" means the user guides and help content we make available for the Services.
- "**Fees**" means the amounts payable for the Services under an Order Form.
- "**Free Tools**" means the letter generators, calculators, templates, guides and other resources on this website.
- "**Order Form**" means an order, quotation, proposal, statement of work or online sign-up that refers to these Terms and sets out the Services, plan, Fees and Subscription Term. Each Order Form forms part of the agreement.
- "**Services**" means the {site} software-as-a-service platform, its mobile and web applications, APIs and Documentation, and any related support we provide.
- "**Subscription Term**" means the period stated in an Order Form, together with any renewal.
- "**User**" means an individual whom the Customer authorises to use the Services under its account. Examples are employees, managers, administrators, contractors, alumni and advisers.
MD],
                ['The Services', 'services', <<<'MD'
{site} is a cloud platform for human resources, payroll and people operations. Depending on the plan and modules in your Order Form, the Services may include:

- core HR, organisation structure and employee records;
- onboarding and exit;
- attendance, shifts, leave and holidays;
- payroll, statutory compliance and tax;
- expenses, assets, helpdesk, performance, learning and engagement;
- self-service, analytics and reports;
- data import and integrations;
- optional AI-assisted features.

We will provide the Services in line with these Terms, the Order Form and the Documentation, with reasonable skill and care. Unless agreed otherwise, the Services are provided in English.

We may improve, change or add features. We will not make a change that materially reduces the core functionality of a subscribed module during a paid Subscription Term, unless a change is required by law, for security, or because a third-party provider has withdrawn a service.
MD],
                ['Using this website and the free tools', 'website', <<<'MD'
You may use this website and the Free Tools for lawful purposes, for your own information and your organisation's internal use.

- **Calculators and estimates** (for example gratuity, CTC, provident fund, statutory bonus, income tax, leave encashment and notice period) are estimates. They are based on the inputs you give, the assumptions shown with each result, and the rules as we understood them on the date stated. They are not legal, tax, payroll or financial advice, and they do not replace the official calculation by your employer or by a government authority.
- **Letter generators and templates** are starting points only. Adapt them to your organisation, and have them checked against the laws that apply to you, before you use them.
- The Free Tools run in your browser. What you type into them is not sent to us, unless you choose to send it, for example through the contact form.
- You must not copy, scrape, frame or resell the website or its content, interfere with its operation, or use it to send unsolicited messages.

The Free Tools are provided "as is", without any warranty. To the extent the law allows, we are not liable for any decision taken in reliance on them.
MD],
                ['Accounts, registration and access', 'accounts', <<<'MD'
- **Registration.** To use the Services, the Customer must give accurate and complete information when it orders or registers, and keep it up to date. We may verify the information, and we may refuse a registration or an order.
- **Administrators.** The Customer appoints one or more administrators. They control who has access, which roles and permissions each User has, and how the Services are configured for the Customer.
- **User accounts.** Each account is personal to one individual. Credentials must not be shared. The Customer is responsible for everything done under its accounts. This does not apply to anything caused by our breach of these Terms.
- **Security of access.** The Customer and its Users must keep credentials confidential and use the security features the Services offer, such as two-step verification and single sign-on, where appropriate. They must tell us promptly at {email} about any unauthorised access or suspected security incident.
- **Age.** The Services and this website are intended for individuals aged 18 or over. Where Applicable Law allows a younger person to be employed, the Customer is responsible for meeting the requirements for processing that person's data (see [Customer responsibilities](#customer-responsibilities)).
MD],
                ['Customer responsibilities', 'customer-responsibilities', <<<'MD'
The Customer is responsible for:

1. **Lawful collection.** Having a valid basis under Applicable Law to collect Customer Data and to have us process it. This includes giving its employees and other Data Principals any notice that the law requires, and obtaining any consent it needs, for example verifiable consent from a parent or lawful guardian where data of a child is involved.
2. **Accuracy.** The accuracy, quality and legality of Customer Data. This includes attendance, salary, tax declarations, bank details and statutory identifiers.
3. **Configuration and decisions.** Its configuration of the Services, including policies, salary structures, statutory applicability, approval workflows, roles and access. It is also responsible for the employment, payroll, tax and compliance decisions it takes using the Services.
4. **Review before use.** Reviewing payroll results, payslips, statutory returns, challans, registers, letters and reports before relying on them, filing them or paying salaries.
5. **Statutory filings and payments.** Making statutory filings and payments on time, to the correct authorities. Examples are provident fund, ESI, professional tax, labour welfare fund, TDS and gratuity.
6. **Data Principal requests.** Responding to requests from its employees and other Data Principals about Customer Data, as the Data Fiduciary. We will assist as set out in [Customer Data and data protection](#data-protection).
7. **Aadhaar.** Collecting and using Aadhaar numbers only where the Aadhaar Act, 2016 and its regulations allow, and never displaying them publicly.
8. **Third-party services.** Its use of any third-party service that it connects to the Services (see [Third-party services and integrations](#third-party)).
9. **Its Users.** Making sure its Users comply with these Terms.
MD],
                ['Responsibilities of Users', 'user-responsibilities', <<<'MD'
Every User must:

- use the Services only for the purposes their organisation allows, and within the access they have been given;
- give true, accurate and complete information, and not impersonate another person or hide material information;
- not attempt to view, change or extract data they are not authorised to see;
- keep their credentials safe, and report any suspected misuse to their organisation or to us;
- follow the rules in [Acceptable use](#acceptable-use);
- not register false, frivolous or vexatious grievances or complaints.

These duties include those of a Data Principal under section 15 of the DPDP Act. Questions about your employment, pay, leave or records are matters for your organisation. Contact your HR team first.
MD],
                ['Subscriptions, fees and payment', 'fees', <<<'MD'
This Section applies where the Customer subscribes to paid Services.

- **Order Form.** The plan, modules, number of employees or Users, Fees, billing interval and Subscription Term are set out in the Order Form. If the Order Form and these Terms conflict, the Order Form prevails for those commercial matters.
- **Business customers.** The Services are offered to businesses and other organisations for their business use, not to consumers.
- **Invoices and payment.** Unless the Order Form says otherwise, we invoice the Fees as stated in the Order Form, and each invoice is payable within 15 days of its date. Payments are made by bank transfer or another method we accept.
- **Taxes.** Fees do not include taxes. Goods and services tax (GST) and any other taxes, duties or levies that apply are added to invoices and are payable by the Customer. If the Customer must deduct tax at source, it will pay the net amount and give us the certificate of deduction in the time the law requires.
- **Price changes.** We will give at least 30 days' written notice before we increase the Fees for an existing subscription. An increase applies from the next billing period, or from renewal if the Order Form says so.
- **Trials.** A free trial lasts for the period we state, and we do not charge for it. At the end of a trial, the Services continue only if the Customer places an order.
- **Refunds.** Fees are non-refundable, except where we issue a credit note under the Order Form or where Applicable Law requires a refund. Fees for an annual or other committed term are not refunded for unused time or quantity.
- **Disputes and late payment.** The Customer must raise any good-faith dispute about an invoice promptly and in writing. The undisputed amount remains payable. If undisputed Fees stay unpaid after we have given written notice and a reasonable opportunity to pay, we may suspend the Services (see [Suspension and termination](#termination)).
MD],
                ['Acceptable use', 'acceptable-use', <<<'MD'
The Customer and its Users must not use the Services or the website to host, display, upload, modify, publish, transmit, store, update or share any information that:

1. belongs to another person, and to which you have no right;
2. is obscene, pornographic, paedophilic, or invasive of another person's privacy, including bodily privacy;
3. insults or harasses anyone on the basis of gender;
4. is racially or ethnically objectionable;
5. relates to or encourages money laundering or gambling, or is an online game that is not permitted by law;
6. promotes enmity between groups on the grounds of religion or caste with intent to incite violence;
7. is harmful to children;
8. infringes any patent, trademark, copyright or other proprietary right;
9. deceives or misleads the recipient about its origin, or knowingly and intentionally communicates misinformation, or information that is patently false and untrue or misleading in nature;
10. impersonates another person;
11. threatens the unity, integrity, defence, security or sovereignty of India, friendly relations with foreign States, or public order, causes incitement to the commission of any cognisable offence, prevents the investigation of any offence, or insults another nation;
12. contains software viruses or any other computer code, file or program designed to interrupt, destroy or limit the functionality of any computer resource; or
13. violates any law for the time being in force.

You must also not:

- break, probe or bypass the security, authentication or tenant isolation of the Services, or test their vulnerability without our written permission;
- access the Services to build a competing product, or copy, reverse engineer or decompile them, except where the law permits this despite this restriction;
- overload the Services, use automated means to access them beyond the APIs and limits we provide, or interfere with other customers' use;
- resell, sublicense or make the Services available to anyone other than the Customer's Users, unless an Order Form allows it;
- use the Services to send spam, or to process data in breach of Applicable Law.

We may remove or disable access to information that breaches this Section, or suspend the accounts concerned (see [Suspension and termination](#termination)). We will also act on orders of a court or an authorised government agency, as Applicable Law requires.
MD],
                ['Intellectual property', 'intellectual-property', <<<'MD'
- **Ours.** We and our licensors own the Services, the website, the Free Tools, the Documentation and all related software, designs, text, logos and know-how, and all intellectual property rights in them. {site} and our logos are our trademarks. Apart from the limited rights expressly given in these Terms, no right or licence is granted to you.
- **Your right to use.** During the Subscription Term, we grant the Customer a non-exclusive, non-transferable right for its Users to use the Services for the Customer's internal business purposes, in line with these Terms and the Order Form.
- **Customer Data.** The Customer owns Customer Data. The Customer grants us a limited right to host, copy, process, transmit and display Customer Data only as needed to provide, secure and support the Services, and to comply with the law.
- **Feedback.** If you give us suggestions or feedback, we may use them freely, without any obligation to you.
- **Aggregated information.** We may use information about how the Services perform and are used, such as uptime, error rates and feature usage counts, to operate and improve the Services. We use it only in a form that does not identify the Customer or any individual. We do not sell Customer Data, and we do not use it to train artificial intelligence models.
MD],
                ['Confidentiality', 'confidentiality', <<<'MD'
"**Confidential Information**" means information that one party discloses to the other and that is marked confidential, or that a reasonable person would understand to be confidential. Customer Data, the Order Form, pricing, and non-public information about the Services are all Confidential Information.

The receiving party will:

- use the other party's Confidential Information only to perform or receive the Services;
- protect it with at least reasonable care;
- disclose it only to its employees, contractors, advisers and service providers who need to know it and are bound by confidentiality obligations at least as protective as these.

These obligations do not apply to information that is or becomes public without the receiving party's fault, was lawfully known to the receiving party already, is lawfully received from a third party without restriction, or is independently developed.

A party may disclose Confidential Information where the law or a court or authority requires it. Where the law allows, it must first give the other party prompt notice. These obligations continue during the agreement and after it ends, for as long as the information remains confidential.
MD],
                ['Customer Data and data protection', 'data-protection', <<<'MD'
**Roles.** For Customer Data, the Customer is the Data Fiduciary, and we act as its Data Processor. These Terms, together with the Order Form, form the contract required by section 8(2) of the DPDP Act. For the limited personal data we collect for our own purposes (described in the [Privacy Policy](/privacy-policy#data-we-collect)), we are the Data Fiduciary.

As the Customer's Data Processor, we will:

1. process Customer Data only to provide the Services and on the Customer's documented instructions. Its use and configuration of the Services count as such instructions. We will tell the Customer if we believe an instruction breaks Applicable Law;
2. make sure that the people we authorise to process Customer Data are bound by confidentiality;
3. maintain reasonable security safeguards, including the technical and organisational measures described in the Privacy Policy, to protect Customer Data against personal data breach. We will review these safeguards as Rule 6 of the Digital Personal Data Protection Rules, 2025 requires, from when that Rule applies;
4. engage sub-processors (for example, cloud hosting and e-mail delivery providers) only under written terms that protect Customer Data at least as well as these Terms. We remain responsible for their performance. A current list is available on request. We will give the Customer notice before a new sub-processor starts processing Customer Data, so that the Customer can raise reasonable objections;
5. assist the Customer, taking into account the nature of the processing, to respond to requests from Data Principals and to meet its obligations on security, breach notification and grievance redressal;
6. notify the Customer without undue delay after becoming aware of a personal data breach affecting Customer Data, in time for the Customer to meet its own obligations to notify affected Data Principals and the Data Protection Board of India. We will give the Customer the information we have, and help it to mitigate the breach. We also report cyber security incidents to CERT-In, as its Directions require;
7. at the end of the Subscription Term, make Customer Data available for export, and later delete it, as described in [Suspension and termination](#termination) and in the Privacy Policy. We will keep only what Applicable Law requires us to keep, including the processing logs that the law requires us to retain;
8. transfer Customer Data outside India only in compliance with Applicable Law, including any restriction notified under section 16 of the DPDP Act;
9. make available the information reasonably needed to show that we comply with this Section, and respond to the Customer's reasonable written questions about our safeguards.

The Customer will give only those instructions that comply with Applicable Law. It confirms that it has the right to let us process Customer Data under these Terms.
MD],
                ['Service availability, support and changes', 'availability', <<<'MD'
- We aim to keep the Services available at all times. We do not guarantee that they will be uninterrupted or error-free. Any service levels or service credits we agree are set out in the Order Form, and they are the Customer's sole remedy for the matters they cover.
- We may carry out planned maintenance. Where practicable, we will do so outside normal Indian business hours and give advance notice. We may carry out urgent maintenance without notice, where it is needed for security or stability.
- Support is provided through the channels and at the hours stated in the Order Form or the Documentation.
- The Services may be affected by events beyond our reasonable control, such as failures of telecommunications or utilities, acts of government, natural disasters, epidemics, war, terrorism, riots, labour disputes outside our own workforce, or cyber attacks despite reasonable safeguards. A party affected by such an event is not liable for the resulting delay or failure, as long as it notifies the other party and takes reasonable steps to limit the effect. This does not excuse an obligation to pay Fees already due.
MD],
                ['Third-party services and integrations', 'third-party', <<<'MD'
The Services can connect to third-party products and services that the Customer chooses to use. Examples are single sign-on providers, attendance devices, accounting and banking systems, background verification providers, webhooks and API clients, and optional external AI model providers.

- The Customer decides whether to turn on each integration. When it does, it instructs us to exchange the relevant Customer Data with that third party.
- Third-party services are governed by their own terms and privacy policies, and the third party is responsible for them. We are not responsible for their availability, accuracy or security. We are also not responsible for how a third party handles data after we have transferred it on the Customer's instruction.
- AI-assisted features that use an external AI model are off unless the Customer turns them on. The Customer's AI data settings control what information may be sent. Passwords, keys and other secrets are never sent. The output of AI features may be inaccurate, and a person must review it before relying on it.
MD],
                ['Payroll, statutory and tax outputs', 'statutory', <<<'MD'
The Services calculate pay, deductions, statutory contributions and taxes, and prepare returns, challans, registers and letters. They do this from the Customer's data and configuration, and from statutory rules that we maintain and date-stamp.

- We work to keep the statutory rules accurate and current. Laws, rates and notifications change, and they can be interpreted differently. Where the Services show that a rule is unverified, out of date or missing, the Services may refuse to finalise payroll. The Customer must not work around this.
- Outputs are tools that help the Customer comply. They are not legal, tax or accounting advice. The Customer remains responsible for checking outputs, for its statutory filings and payments, and for its compliance with labour, tax and social security laws.
- If the Customer believes that a statutory rule in the Services is wrong, it should tell us promptly. We will review the rule and, where needed, correct it.
MD],
                ['Suspension and termination', 'termination', <<<'MD'
- **Suspension.** We may suspend access to all or part of the Services, in proportion to the issue and for as long as it lasts:
  - where it is reasonably necessary to prevent a security threat or harm to the Services or to others;
  - where use breaches [Acceptable use](#acceptable-use) or Applicable Law;
  - where a court or authority requires it;
  - where undisputed Fees remain unpaid after written notice (see [Subscriptions, fees and payment](#fees)).

  Where it is lawful and practicable, we will give notice first and restore access promptly once the cause is resolved.
- **Term.** The agreement continues for as long as an Order Form is in force. Renewal follows the Order Form.
- **Termination for cause.** Either party may terminate the agreement or an Order Form by written notice:
  - if the other party materially breaches these Terms and does not cure the breach within 30 days of receiving notice of it; or
  - if the other party becomes insolvent, enters liquidation or a resolution process, or ceases business.
- **Effect of termination.**
  - Access to the Services ends, and all unpaid Fees for the period up to termination become payable.
  - For 30 days after termination, or any longer period stated in the Order Form, the Customer may export its Customer Data using the export features or by asking us. Exports are delivered as encrypted packages.
  - After that period, we delete Customer Data in line with our offboarding process and the Privacy Policy. We keep only what Applicable Law requires.
- **Survival.** The sections on intellectual property, confidentiality, Customer Data and data protection, disclaimers, limitation of liability, indemnification, governing law and dispute resolution, and the general terms, and any other terms that by their nature should survive, continue after the agreement ends.
MD],
                ['Disclaimers', 'disclaimers', <<<'MD'
The Services are provided as described in these Terms and the Documentation. Except as expressly stated in these Terms, and to the fullest extent Applicable Law permits, we make no other warranty, representation or condition, whether express or implied, including any implied warranty of merchantability, fitness for a particular purpose or non-infringement.

We do not warrant that the Services will meet every requirement of the Customer, or that they will be free of all errors.

Information on this website, including the Free Tools, glossary, guides and templates, is general information. It may not be complete or current, and it is not professional advice.
MD],
                ['Limitation of liability', 'liability', <<<'MD'
To the fullest extent Applicable Law permits:

1. **No indirect loss.** Neither party is liable to the other for any indirect, incidental, special, consequential or punitive loss. Neither party is liable for any loss of profits, revenue, business, goodwill or anticipated savings, whether direct or indirect, even if it was told such loss was possible.
2. **Cap.** Each party's total aggregate liability arising out of or relating to the agreement, whether in contract, tort (including negligence) or otherwise, is limited to the Fees paid and payable by the Customer for the Services in the twelve months immediately before the event giving rise to the claim. Where the Services are provided free of charge, our total liability is limited to ₹10,000 (ten thousand rupees).
3. **Exclusions.** The limits in this Section do not apply to:
   - the Customer's obligation to pay Fees;
   - either party's obligations under [Indemnification](#indemnity);
   - liability for fraud, or for wilful misconduct;
   - any liability that cannot be limited or excluded under Applicable Law.

Each party has a duty to take reasonable steps to mitigate its loss.
MD],
                ['Indemnification', 'indemnity', <<<'MD'
- **By us.** We will defend the Customer against any third-party claim alleging that the Services, used in line with these Terms, infringe that third party's intellectual property rights in India. We will pay the damages and costs finally awarded, or agreed by us in settlement. If such a claim is made or appears likely, we may modify the Services so that they do not infringe, obtain a licence, or end the affected Services and refund any prepaid Fees for the unused period.

  We have no obligation for claims arising from Customer Data, from third-party services, from modifications not made by us, or from use in combination with anything we did not provide.
- **By the Customer.** The Customer will defend us against any third-party claim, including a claim by its employees or a regulator, arising from:
  - Customer Data;
  - its or its Users' breach of [Customer responsibilities](#customer-responsibilities), [Responsibilities of Users](#user-responsibilities) or [Acceptable use](#acceptable-use);
  - its employment, payroll or compliance decisions.

  The Customer will pay the damages, fines and costs finally awarded, or agreed by it in settlement.
- **Procedure.** The party seeking protection must:
  - promptly notify the other party of the claim;
  - let it control the defence and settlement, though no settlement may admit fault on behalf of the protected party without its consent;
  - give reasonable help, at the other party's cost.
MD],
                ['Governing law and dispute resolution', 'governing-law', <<<'MD'
These Terms and any dispute arising out of or relating to them are governed by the laws of India.

1. **Negotiation.** The parties will first try to resolve any dispute through good-faith discussions between senior representatives, for 30 days from written notice of the dispute.
2. **Arbitration.** A dispute that is not resolved in that time will be referred to final and binding arbitration by a sole arbitrator, under the Arbitration and Conciliation Act, 1996. The parties will appoint the arbitrator jointly. If they cannot agree, the arbitrator is appointed in line with that Act. The seat and venue of arbitration is {city}, and the proceedings will be conducted in English.
3. **Courts.** Subject to the arbitration clause, the courts at {city} have exclusive jurisdiction. Either party may apply to those courts for interim or urgent relief.
MD],
                ['Changes to these Terms', 'changes', <<<'MD'
We may update these Terms from time to time, for example to reflect changes in the Services or in the law. The version and "last updated" date at the top of this page show which version applies.

- For website visitors, an updated version applies from when it is published here.
- For Customers, we will give at least 30 days' notice of any change that materially and adversely affects them, by e-mail to the account's administrators or by a notice in the Services. The change takes effect at the end of the notice period. If the Customer does not accept it, the Customer may end the affected subscription before the change takes effect, without paying any early termination charge.
- A change required by law, or a change needed to address a security risk, may take effect sooner.

Terms agreed in a signed Order Form for a fixed term are not changed by an update to these Terms during that term, unless the Customer agrees.
MD],
                ['General', 'general', <<<'MD'
- **Entire agreement.** These Terms, the Order Forms and the Privacy Policy together form the entire agreement between the parties about the Services. They replace any earlier understanding. If they conflict, the order of precedence is:
  1. a signed Order Form;
  2. these Terms;
  3. the Documentation.
- **Assignment.** Neither party may assign the agreement without the other's written consent, which may not be unreasonably withheld. Either party may, however, assign it to a successor in a merger, acquisition or transfer of substantially all of the relevant business, by giving notice.
- **Independent contractors.** The parties are independent contractors. These Terms do not create any partnership, agency or employment relationship.
- **Notices.** Legal notices to us must be sent in writing to our registered office, with a copy by e-mail to {email}. Notices to the Customer may be sent to the address or e-mail in its Order Form or account. A notice by e-mail is given when it is sent, unless the sender receives a delivery failure message.
- **Severability and waiver.** If any provision is held invalid, the rest remains in force. A failure or delay in enforcing a right is not a waiver of that right.
- **Third parties.** No person other than the parties has any right to enforce these Terms.
MD],
                ['Grievance Officer and contact', 'contact', <<<'MD'
For questions about these Terms, or to report content or conduct that breaches them, contact us at {email}.

Complaints about the Services or about personal data can be made to our Grievance Officer, whose details are below. They are handled as described under [Grievance redressal](/privacy-policy#grievances) in our Privacy Policy: we acknowledge a complaint within 24 hours and resolve it within 7 days of receiving it.
MD, true],
            ],
            'The terms that govern PeopleOS, the HR, payroll and people operations platform by Markedge Technologies, and the use of this website and its free tools.');
    }

    private static function privacyPage(): array
    {
        return self::document(self::PRIVACY, 'Privacy Policy',
            'This policy explains how {company} collects, uses, shares and protects personal data when you visit this website or use {site}, and how you can exercise your rights.',
            [
                'Employers control their employees’ data in {site}. We process it for them, on their instructions.',
                'We collect our own data only for the website, enquiries, customer accounts and running the service.',
                'Bank, PAN, Aadhaar and other identity numbers are encrypted and shown masked by default.',
                'We never sell personal data and never use customer data to train AI models.',
                'Analytics and advertising cookies load only if you accept them.',
                'Questions or complaints: our Grievance Officer acknowledges within 24 hours and resolves within 7 days.',
            ],
            [
                ['Who we are and what this policy covers', 'about', <<<'MD'
{site} is a cloud platform for HR, payroll and people operations, provided by {company} ("**Markedge**", "**we**", "**us**", "**our**").

This policy applies to personal data that we process:

- when you visit this website, use its free tools or contact us;
- when an organisation (a "**Customer**") subscribes to {site}, and its administrators, employees and other users (each a "**User**") use it;
- about people whose details a Customer records in {site}, such as employees, former employees, candidates for onboarding, family members, nominees and emergency contacts.

It is published as required by the Information Technology Act, 2000 and the Information Technology (Reasonable Security Practices and Procedures and Sensitive Personal Data or Information) Rules, 2011 (the "**SPDI Rules**"). It also gives the notice required by the Digital Personal Data Protection Act, 2023 (the "**DPDP Act**") and the Digital Personal Data Protection Rules, 2025, as their provisions come into force. Most obligations under the DPDP Act and Rules apply from 13 May 2027.

Words with capital letters that are not defined here have the meanings given in our [Terms & Conditions](/terms-and-conditions).
MD],
                ['Our two roles: for our customers, and for ourselves', 'roles', <<<'MD'
Who decides why and how your data is processed depends on how we came to hold it.

| Situation | Who decides (Data Fiduciary) | Our role |
| --- | --- | --- |
| Your employer, or another Customer, records your details in {site}, or you use {site} through its account | That Customer | **Data Processor**: we process the data only to provide the service, on the Customer's instructions |
| You visit this website, use a free tool, send an enquiry or apply for an account | Markedge | **Data Fiduciary** |
| You are a contact at a Customer for contracts, billing or support | Markedge | **Data Fiduciary** |
| We keep security, audit and service logs to run, protect and improve {site} | Markedge for its own security and service purposes; the Customer for the content of its records | Data Fiduciary for our purposes, and Data Processor for the Customer |

If you are an employee or other User of a Customer, your employer's own privacy notice explains how it uses your data. Requests about that data should go first to your employer (see [Your rights](#rights)).
MD],
                ['Personal data we collect', 'data-we-collect', <<<'MD'
### Website visitors and enquiries

- **Contact form:**
  - your name, work e-mail, company, mobile number and the country code you choose;
  - team size and your message;
  - the page you sent the form from;
  - where your visit came from, such as campaign tags, ad click identifiers, the referring site, the first page you visited and when.
- **Mobile number check:** we text you a one-time code to confirm the number. The code is valid for 10 minutes and is stored only in a scrambled (hashed) form.
- **Network information:** your IP address, which we store with your enquiry only as a keyed hash (it cannot be read back) to stop abuse. Our servers may also log the technical details every browser sends, such as the IP address and browser type, for security.
- **Your choices:** your cookie choice, and whether you have dismissed an announcement, are stored in your own browser (see [Cookies and similar technologies](#cookies)).

The free calculators and letter generators run in your browser. What you type into them is not sent to us.

### Customer accounts, sign-up and billing

- Names, job titles, work e-mail addresses and phone numbers of the Customer's contacts and administrators.
- Billing details, such as the organisation's legal name, billing address, GST registration number or other tax registration, and payment references.
- If you apply for an account, the details you give us, and a record of your acceptance of our Terms and this policy, with the versions, time and IP address.
- Our correspondence with you, and support requests.

### Data a Customer records about its people (Customer Data)

The Customer decides what to record, according to the modules and settings it uses. This may include:

- **Identity and contact:**
  - name, photograph, date of birth, gender, marital status, nationality and blood group;
  - personal and work contact details, and addresses.
- **Employment:**
  - employee code, company, department, designation, grade, location, manager and employment dates;
  - employment history, documents, letters, performance, learning, engagement, helpdesk, assets, expenses and travel records;
  - exit and alumni records.
- **Attendance and leave:**
  - shifts, check-in and check-out times and the method used;
  - attendance device records (employee code, time and direction);
  - leave applications and balances, holidays, regularisation and overtime.
  - Where the Customer turns them on, location at check-in or during working hours, Wi-Fi network details, and photographs taken at check-in through a mobile app.
- **Salary, payroll and bank:**
  - salary structure, CTC, earnings, deductions, reimbursements, arrears, loans, payslips, full and final settlements and gratuity;
  - bank name, account number and IFSC.
- **Tax and statutory identifiers:**
  - PAN, Aadhaar number, Universal Account Number (UAN), provident fund and ESI numbers, and passport, driving licence, visa and other government ID numbers, with copies of documents where uploaded;
  - income tax declarations and proofs, and details of previous employers.
- **Family, nominees and emergency contacts:** names, relationships, dates of birth, nomination shares and guardians. These may include children.
- **Health-related information**, where needed for employment benefits or legal obligations: blood group, disability status for ESI, health insurance policies and insured family members, maternity records, and medical documents that the Customer or employee chooses to upload.

We do not store fingerprints, face templates or other biometric templates. Attendance devices send us only punch records.

### Account, device and technical information

For people who sign in to {site}:

- login identifiers, and password (stored only as a one-way hash);
- two-step verification settings (encrypted), single sign-on identifiers, and session and "remember me" information;
- IP addresses, browser and device information, a device identifier for web check-in where used, and timestamps;
- an audit trail of actions taken in the service.

### Sensitive personal data

Under the SPDI Rules, passwords, financial information (such as bank account details), health information and biometric information are "sensitive personal data or information". We process such information about a Customer's people only as its Data Processor, under our contract with the Customer, and only to provide the service.
MD],
                ['How we use personal data', 'purposes', <<<'MD'
### Customer Data

We use Customer Data only to provide {site} to the Customer, on its instructions. This includes:

- hosting it, running the features the Customer uses, and producing payslips, returns, letters and reports;
- providing support that the Customer requests;
- keeping the service secure, and investigating misuse;
- meeting our own legal obligations.

We do **not** sell Customer Data, use it for advertising, or use it to train artificial intelligence models.

The Customer, as Data Fiduciary, decides its purposes and its lawful basis. For employee data, this is usually the "legitimate use" for purposes of employment in section 7(i) of the DPDP Act, another legitimate use in section 7 (such as a disclosure to the State that a law requires), or the employee's consent.

### Our own purposes

| Purpose | Data | Basis |
| --- | --- | --- |
| Reply to enquiries, arrange demonstrations and follow up on them | Contact form details | You give them voluntarily for this purpose (section 7(a) of the DPDP Act); you can ask us to stop at any time |
| Check that a mobile number belongs to the person who gave it | Mobile number, one-time code | You give it voluntarily for this purpose (section 7(a) of the DPDP Act) |
| Understand how the website is used and measure our advertising, if we turn these tools on | Cookie and device identifiers, pages visited, campaign tags | Your consent, through the cookie banner |
| Set up and manage customer accounts, contracts and sign-up applications | Customer contact, sign-up and acceptance records | Contract, and the consent given at sign-up |
| Invoice, collect payment and keep accounts | Billing details | Contract, and compliance with tax and company laws |
| Secure the service, prevent fraud and abuse, and investigate incidents | Logs, IP addresses, audit trail | Required by law: the CERT-In Directions, the SPDI Rules (rule 8) and, from when they apply, Rules 6 and 8 of the DPDP Rules |
| Comply with court orders and lawful requests from authorities | As required | The legitimate uses in section 7 of the DPDP Act, such as disclosure to the State required by law (section 7(d)) or compliance with a court order (section 7(e)) |

We will ask for fresh consent before we use your personal data for a new purpose that needs it.
MD],
                ['Responsibilities of customer organisations', 'customer-responsibilities', <<<'MD'
Each Customer is the Data Fiduciary for the data it records in {site}, and it is responsible for:

- giving its employees and other Data Principals a clear notice of what it collects and why, and obtaining any consent it needs;
- obtaining verifiable consent from a parent or lawful guardian before recording a child's personal data, where the law requires it, for example for a nominee or dependant under 18;
- collecting only what it needs, keeping it accurate, and deciding how long to keep it, in line with labour, tax and social security laws;
- setting up roles and permissions, so that people see only what they need;
- collecting Aadhaar numbers only where the law allows, and never displaying them publicly;
- deciding whether to turn on optional features and integrations, such as location or photographs at check-in, external AI features, single sign-on, webhooks or data exports;
- answering requests and grievances from its employees and other Data Principals, with our assistance;
- notifying the Data Protection Board of India and affected people of a personal data breach, where the DPDP Act requires it. We notify the Customer promptly so that it can do this (see [Security incidents](#incidents)).
MD],
                ['How we share personal data', 'sharing', <<<'MD'
We share personal data only as follows:

- **Within the Customer's organisation.** People see Customer Data according to the roles and permissions the Customer sets. For example, a manager sees their team's leave, and HR sees employee records.
- **With service providers (sub-processors)** who help us run the service, under written contracts that require them to protect the data and to use it only on our instructions. They are:
  - cloud hosting and storage;
  - e-mail delivery;
  - SMS delivery for the website's mobile number check;
  - payment processing, when online payments are offered;
  - website font delivery, and, if turned on with your consent, analytics and advertising tools.

  The current list of sub-processors is available on request. We give Customers notice before a new sub-processor starts processing Customer Data.
- **With third parties the Customer chooses.** These are integrations that the Customer turns on (see [Third-party integrations and AI features](#integrations)), such as its single sign-on provider, banks, auditors and statutory portals, or an external AI provider.
- **For legal reasons.** We share data where a law, a court or an authorised government agency requires it. This includes the Indian Computer Emergency Response Team (CERT-In) and agencies lawfully authorised to request information. We also share it to protect the rights, safety or property of our users, the public or Markedge.
- **In a business transfer.** We share data if Markedge is involved in a merger, acquisition or sale of assets. The recipient must continue to protect it as this policy describes.

We do not sell personal data, and we do not share it for third parties' own marketing.
MD],
                ['Third-party integrations and AI features', 'integrations', <<<'MD'
{site} can connect to other services when a Customer chooses. Examples are:

- single sign-on through OpenID Connect;
- attendance devices;
- APIs, user provisioning and webhooks;
- data exports to the Customer's own systems;
- background verification;
- AI-assisted features.

- **AI features** that use an external AI model are off by default. They work only when the platform has an AI provider set up and the Customer allows external processing. Before anything leaves {site}, each fact and question is checked against the Customer's AI data setting:
  - "none" sends nothing;
  - the default setting withholds bank and statutory identifiers, salary and other amounts, ratings, health, grievance and personal contact data;
  - passwords, keys, tokens and other secrets are never sent, under any setting.

  External AI requests are recorded in an audit log. We do not use Customer Data to train AI models.
- **Other integrations** send only the data needed for the purpose the Customer configured. The receiving service's own terms and privacy policy apply to data it receives.
MD],
                ['Where data is stored and transfers outside India', 'storage', <<<'MD'
We host {site} {hosting}. Customers can ask us where their data is stored.

Some service providers, such as website analytics, advertising and font delivery services, may process data outside India.

Where personal data is transferred outside India, we do so in line with:

- Rule 7 of the SPDI Rules: the recipient must ensure the same level of protection, and the transfer must be necessary for a lawful contract or made with consent;
- section 16 of the DPDP Act and Rule 15 of the DPDP Rules, which allow the government to restrict transfers to particular countries, as they apply from time to time.
MD],
                ['How we protect personal data', 'security', <<<'MD'
We use reasonable security practices and procedures, designed to protect personal data against unauthorised access, use, disclosure, alteration and loss. They include:

- **Encryption of sensitive identifiers.** Bank account numbers, PAN, Aadhaar, UAN, provident fund and ESI numbers, government ID numbers, two-step verification secrets and other confidential fields are encrypted in the database.
- **Masking.** These numbers are shown masked by default. Revealing a full number requires permission, and a reason where the Customer requires one, and each reveal is recorded.
- **Encrypted connections.** The service is accessed over encrypted connections (HTTPS).
- **Separation between customers.** Each Customer's data is separated from other Customers' data at the data layer, and checks prevent access across Customers.
- **Access control.** Role-based permissions limit access to the people who need it, and can be limited further to particular companies, locations or teams. Customers can require two-step verification and set allowed IP addresses.
- **Audit trail.** Changes are recorded in a tamper-evident audit trail, in which each entry is linked to the one before it. The chain is checked every day.
- **Controlled support access.** Our staff can enter a Customer's workspace only to provide support. They must give a reason, each session is time-limited, and every entry is recorded in the Customer's own audit trail. Two-step verification is required for our platform operators.
- **Exports.** Data exports are delivered as encrypted packages. Download links are short-lived, and packages are deleted after 7 days.
- **Further safeguards.** Uploaded files are checked by their content, not only their name, and sensitive values are redacted from system logs. Our staff and contractors are bound by confidentiality.

No method of transmission or storage is completely secure. We review and improve our safeguards regularly. From when they apply, we will maintain at least the safeguards set out in Rule 6 of the DPDP Rules, 2025.
MD],
                ['How long we keep personal data', 'retention', <<<'MD'
We keep personal data only for as long as it is needed for the purpose for which it was collected, or for as long as a law requires.

- **Customer Data** is kept for as long as the Customer's subscription lasts. After that, it is kept for as long as the Customer instructs, and then deleted (see [Deletion and account closure](#deletion)). A Customer decides how long to keep each kind of record, taking into account the periods that labour, tax and social security laws require for registers, payroll and statutory records.
- **Enquiries and sign-up applications** are kept for as long as we need them to respond to you and follow up. If you become a Customer, they are kept for the life of the relationship. We then delete them, unless a law requires us to keep them.
- **Billing and contract records** are kept for the periods required by tax and company laws.
- **Security and audit logs** are kept for at least the periods the law requires. This includes 180 days under the CERT-In Directions and, from when they apply, one year under Rules 6 and 8 of the DPDP Rules. The tamper-evident audit trail is kept for the life of the Customer's account, so that records stay verifiable.
- **Backups.** Where personal data is held in backup copies, it is overwritten in the normal backup cycle. Data deleted from the live service may remain in backups until that happens. Until then, it stays protected and is not used.
MD],
                ['Deletion and account closure', 'deletion', <<<'MD'
- **Customer accounts.** When a subscription ends, the Customer can export its data as an encrypted package. When the Customer instructs us to delete its data, we delete it through a controlled process:
  - an export is offered first;
  - two of our operators must approve;
  - a 14-day cooling-off period applies before anything is removed.

  Data subject to a legal hold, or that a law requires us to keep, is retained until the hold ends or the period expires. We keep a deletion record of what was deleted and when.
- **Employees and other Users.** Your employer controls your records in {site}, and decides what to delete and when, subject to the law. Please contact your employer's HR team. If you write to us, we will pass your request to your employer and help it to respond.
- **Website and enquiry data.** You can ask us to delete your enquiry or account application details at any time, using the details under [Contact us and Grievance Officer](#contact). You can clear what this website stores in your browser through your browser settings.
MD],
                ['Your rights', 'rights', <<<'MD'
Subject to the law, you have the right to:

- **access**: a summary of your personal data that we process and of the processing, and the identities of others with whom we have shared it;
- **correction, completion and updating** of inaccurate or incomplete personal data;
- **erasure** of personal data that is no longer needed, unless a law requires us to keep it;
- **withdraw consent** at any time, as easily as you gave it, for processing that is based on consent. This does not affect processing already carried out;
- **grievance redressal**: a response from our Grievance Officer (see [Grievance redressal](#grievances));
- **nominate** another person to exercise your rights in the event of your death or incapacity.

**How to make a request.** Write to {privacy_email} with your name, your e-mail address or phone number as known to us, the organisation through which you use {site} (if any), and what you are asking for. We may ask you to verify your identity before we act.

**If your data is Customer Data**, your employer is the Data Fiduciary, and it decides on your request. Your employer's HR team can often help directly, for example through profile change requests in {site}. If you contact us, we will forward your request to the Customer without delay, tell you that we have done so, and help the Customer to respond.

Under section 15 of the DPDP Act, you must not impersonate another person, suppress material information, or file a false or frivolous grievance. You must give only verifiably authentic information when you ask for a correction.
MD],
                ['Grievance redressal', 'grievances', <<<'MD'
If you have a question, concern or complaint about how your personal data is processed, or about the Services, contact our Grievance Officer (details under [Contact us and Grievance Officer](#contact)) at {grievance_email}.

- We acknowledge your grievance within 24 hours.
- We resolve it within 7 days of receiving it, and tell you the outcome and the reasons. This is within the period of one month allowed by the SPDI Rules, and within the period of 90 days allowed by the DPDP Rules.
- If your grievance concerns Customer Data, we forward it to the Customer within the same time and help it to respond.

If you are not satisfied with our response, then, from when the relevant provisions of the DPDP Act are in force, you may complain to the **Data Protection Board of India** ([dpbi.gov.in](https://dpbi.gov.in)). The DPDP Act requires you to use our grievance process first.
MD],
                ['Cookies and similar technologies', 'cookies', <<<'MD'
This website and {site} use a small number of cookies and similar browser storage. Analytics and advertising tools are used only if we turn them on **and** you accept them in the cookie banner. Until you choose, nothing from them loads.

| Name | What it does | How long | Kind |
| --- | --- | --- | --- |
| Session cookie | Keeps your visit or signed-in session working, and protects forms | 2 hours after your last activity | Strictly necessary |
| XSRF-TOKEN | Protects forms against cross-site request forgery | As for the session | Strictly necessary |
| remember_web_… | Keeps you signed in, if you tick "remember me" | Up to about 400 days, or until you sign out | Strictly necessary (your choice) |
| peopleos_workspace | Remembers which organisation's sign-in page to show (it holds an encrypted organisation reference only) | 1 year | Preference |
| ps-consent (browser storage) | Remembers your cookie choice | Until you clear it | Strictly necessary |
| ps-attribution (browser storage) | Remembers where your visit came from, such as campaign tags, so that it can be sent with the contact form | For the visit; kept longer only if you accept cookies | Analytics (consent for longer storage) |
| ps-announce:… (browser storage) | Remembers that you dismissed an announcement | Until you clear it | Preference |
| peopleos.device (browser storage) | Identifies the device used for web check-in, where the employer uses it | Until you clear it | Strictly necessary for that feature |
| pos-… (browser storage) | Remembers interface choices in the workspace, such as an open panel | Until you clear it, or for the visit | Preference |

- **Third-party content.** Website fonts are delivered by Bunny Fonts, which receives your IP address to deliver the font files. It does not set cookies. Videos are loaded from YouTube (in its privacy-enhanced mode) or Vimeo (with "do not track"), and only when you press play.
- **Analytics and advertising (only with your consent).** These may include Google Analytics, Google Tag Manager, Google Ads, the Meta Pixel, the LinkedIn Insight Tag and Microsoft Clarity. They set their own cookies under their own privacy policies. If you send the contact form after accepting, they may record that an enquiry was made.
- **Your choices.** You can change your choice at any time with "Cookie settings" in the footer, when it is shown, or by clearing this site's data in your browser. Blocking strictly necessary cookies may stop sign-in or forms from working.
MD],
                ['Children', 'children', <<<'MD'
This website and {site} are not directed at children (people under 18), and we do not knowingly collect children's personal data for our own purposes. We do not track children, monitor their behaviour or target advertising at them.

A Customer may record a child's details, for example as a nominee, dependant or insured family member, or, where the law allows, as a young employee. In that case, the Customer is responsible for obtaining verifiable consent from the child's parent or lawful guardian where the law requires it (section 9 of the DPDP Act, and Rule 10 of the DPDP Rules), and for processing the data only for the child's benefit.
MD],
                ['Security incidents', 'incidents', <<<'MD'
We maintain procedures for detecting, responding to and recovering from security incidents.

- We report cyber security incidents to CERT-In within 6 hours of noticing them, where its Directions require it.
- **If a personal data breach affects Customer Data**, we notify the affected Customer without undue delay. We give it the information it needs to notify the people affected and the Data Protection Board of India, and we help it to contain the breach and reduce the harm.
- **If a breach affects personal data for which we are the Data Fiduciary**, then, from when Rule 7 of the DPDP Rules applies, we will tell the people affected without delay. We will explain what happened, the likely consequences, what we are doing about it, the steps they can take to protect themselves, and whom to contact. We will inform the Data Protection Board of India without delay, and give it a full report within 72 hours of becoming aware of the breach, or within any longer period the Board allows.
MD],
                ['Changes to this policy', 'changes', <<<'MD'
We may update this policy, for example when we change the service or when the law changes. The version and "last updated" date at the top show which version applies.

If we make a material change, we will tell Customers in advance by e-mail or in {site}. Where the change affects processing based on your consent, we will ask for your consent again where the law requires it.
MD],
                ['Contact us and Grievance Officer', 'contact', <<<'MD'
For privacy questions, to exercise your rights or to make a complaint, write to {privacy_email}.

Our Grievance Officer, who also answers questions about our processing of personal data on Markedge's behalf, can be reached using the details below.
MD, true],
            ],
            'How Markedge Technologies collects, uses, shares and protects personal data on this website and in PeopleOS, and how to exercise your privacy rights.');
    }
}
