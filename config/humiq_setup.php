<?php

/*
| Setup catalogue (HROne parity): one place per module where a client's administrator configures HumIQ, like
| HROne's Setup. Each module lists
|   settings      typed tenant settings (SettingsRepository keys) the module reads, with label, help and validation;
|   policy_types  Policy Engine types (config humiq.policies.types) that drive the module per employee group;
|   links         the module's masters and configuration screens (Filament resource or page classes; a link the
|                 viewer cannot open is not shown).
| A setting is listed only when code reads it: nothing here is configuration without effect. Defaults live in
| humiq.settings; a tenant row overrides them.
|
| Setting types: boolean, number, text, textarea, select (options or options_from), radio (options with `descriptions`, one line under
| each choice), multiselect (options or options_from), roles,
| date (a select may be `nullable`: blank allowed; a text may carry a `pattern`), matrix (rows × boolean columns, stored as {row: {column: bool}}; `rows` or `rows_from` a config list, `columns`) and
| file (an image or document on the documents disk; `accept` image|document, `max_kb`; `public` lets every signed-in person of
| the organisation fetch it, e.g. the logo, otherwise settings.view; every fetch goes through SettingFiles, signed and audited).
| A setting may carry a `group` (a heading such as HROne's Expense / Travel / Exceptional expense): a module whose settings
| are grouped shows one block per group. A setting may carry `visible_when` => [other key => [values]]: it is shown (and
| saved) only while that other setting of the same module holds one of those values, and must be answered while shown.
*/

return [
    'modules' => [
        'core' => [
            'label' => 'Core HR',
            'description' => '',
            'icon' => 'heroicon-o-building-office-2',
            'settings' => [
                ['key' => 'branding.display_name', 'label' => 'Organisation name shown to employees', 'type' => 'text', 'max' => 120, 'group' => 'Enterprise', 'help' => ''],
                ['key' => 'employee.code.prefix', 'label' => 'Default employee code prefix', 'type' => 'text', 'max' => 12, 'group' => 'Employee', 'help' => ''],
                ['key' => 'employee.code.padding', 'label' => 'Digits in the running number', 'type' => 'number', 'min' => 1, 'max' => 10, 'group' => 'Employee'],
                ['key' => 'documents.expiry.reminder_days', 'label' => 'Remind about expiring documents (days before)', 'type' => 'number', 'min' => 0, 'max' => 365, 'group' => 'Employee', 'help' => 'A document type can set its own alert days.'],
                // HROne setup parity CA-2 (Organization → Enterprise, Company → Theme).
                ['key' => 'branding.website', 'label' => 'Website', 'type' => 'text', 'max' => 255, 'group' => 'Enterprise', 'help' => 'Printed in letters as {{ organisation.website }}.'],
                ['key' => 'organisation.industry', 'label' => 'Nature of industry', 'type' => 'select', 'options_from' => 'industries', 'nullable' => true, 'group' => 'Enterprise', 'help' => 'The default for new companies and establishments.'],
                // Data import DI-1 (decision D5): the organisation's own dimension, named as the organisation calls it.
                ['key' => 'organisation.dimension_label', 'label' => 'Name of your own organisation dimension', 'type' => 'text', 'max' => 40, 'group' => 'Enterprise', 'help' => ''],
                ['key' => 'branding.logo_path', 'label' => 'Logo', 'type' => 'file', 'accept' => 'image', 'max_kb' => 5120, 'public' => true, 'group' => 'Enterprise', 'help' => 'PNG or JPEG up to 5 MB.'],
                // The HumIQ colour themes (App\Support\Branding\Themes): HumIQ Iris, or Navy & Teal from the HumIQ logo.
                ['key' => 'branding.theme', 'label' => 'Theme', 'type' => 'radio', 'options_from' => 'themes', 'group' => 'Enterprise', 'help' => ''],
                ['key' => 'branding.theme_colour', 'label' => 'Workspace colour (hex, e.g. #0f766e)', 'type' => 'text', 'max' => 7, 'pattern' => '/^#[0-9a-fA-F]{6}$/', 'group' => 'Enterprise', 'help' => ''],
                ['key' => 'branding.employee_may_change_theme', 'label' => 'Employees may change the theme and light / dark', 'type' => 'boolean', 'group' => 'Enterprise', 'help' => ''],
                // Workspace brand (WorkspaceIdentity): what the top of the menu shows. Managed by the organisation's own
                // administrator (settings.update): the companies and their logos are theirs, and they change with the group.
                ['key' => 'branding.workspace_identity', 'label' => 'Name and logo at the top of the menu', 'type' => 'radio', 'group' => 'Workspace brand',
                    'options' => [
                        'auto' => 'Automatic',
                        'organisation' => 'The organisation',
                        'company' => 'One company, for everyone',
                        'own_company' => 'Each person\'s own company',
                        'humiq' => 'HumIQ',
                    ],
                    'descriptions' => [
                        'auto' => 'With one company: that company. With several: the organisation.',
                        'organisation' => 'The organisation name shown to employees and the logo above, for everyone.',
                        'company' => 'The company you choose below, for everyone in every company.',
                        'own_company' => 'For groups with several companies: each employee sees the company they work for; people who are not employees of one company (such as administrators) see the organisation.',
                        'humiq' => 'The HumIQ name, with your logo in place of the HumIQ mark when you have one.',
                    ],
                    'help' => ''],
                ['key' => 'branding.workspace_company_id', 'label' => 'Company to show', 'type' => 'select', 'options_from' => 'companies', 'nullable' => true, 'group' => 'Workspace brand',
                    'visible_when' => ['branding.workspace_identity' => ['company']],
                    'help' => ''],
                // Branded sign-in (HROne-style): the browser remembers the organisation after a sign-in (RememberedWorkspace).
                ['key' => 'branding.sign_in_page', 'label' => 'Show your organisation on the sign-in page', 'type' => 'boolean', 'group' => 'Sign-in page', 'help' => 'Shown on a device after someone signs in there once.'],
                ['key' => 'branding.sign_in_picture_path', 'label' => 'Sign-in page picture', 'type' => 'file', 'accept' => 'image', 'max_kb' => 5120, 'public' => true, 'group' => 'Sign-in page', 'help' => 'PNG or JPEG up to 5 MB, landscape, about 1600 × 1200.'],
                // HROne setup parity CA-3 / CA-4 (Employee → Skill proficiency, Document).
                ['key' => 'skills.profile_scale', 'label' => 'Proficiency levels for profile skills and career path steps', 'type' => 'select', 'options_from' => 'skill_scales', 'group' => 'Employee', 'help' => 'Built-in: Beginner, Intermediate, Advanced, Expert.'],
                ['key' => 'documents.block_joining_without_mandatory', 'label' => 'Refuse joining while a document mandatory for onboarding is missing', 'type' => 'boolean', 'group' => 'Employee', 'help' => ''],
                // Documents governance: the rules are set on each document type (Retention step); this switch lets the daily run act.
                ['key' => 'documents.retention.enabled', 'label' => 'Apply document retention rules daily', 'type' => 'boolean', 'group' => 'Employee', 'help' => 'Files deleted by a rule cannot be restored.'],
                // HROne setup parity CA-6 (Employee → Profile access, Social profile access).
                ['key' => 'profile.section_visibility', 'label' => 'Profile sections each audience sees', 'type' => 'matrix', 'rows_from' => 'humiq.profile.sections', 'columns' => ['employee' => 'For employee', 'manager' => 'For manager', 'others' => 'For others'], 'group' => 'Profile access', 'help' => 'People who maintain employee records always see everything.'],
                // HROne parity MS-3 (Employee → Profile changes by the employee; owner decisions SSE-1 / SSE-2 open).
                ['key' => 'profile.self_edit.sections', 'label' => 'What employees change themselves on My profile', 'type' => 'matrix', 'rows_from' => 'humiq.profile.self_edit_sections', 'columns' => ['editable' => 'Employee may change it', 'needs_approval' => 'Needs approval'], 'group' => 'Profile changes', 'help' => 'Bank account and identifiers always need approval.'],
                ['key' => 'profile.self_edit.legal_identity', 'label' => 'Employees may ask to correct their legal name and date of birth', 'type' => 'boolean', 'group' => 'Profile changes', 'help' => 'Always with approval and a supporting document.'],
                ['key' => 'profile.self_edit.lock_during_bgv', 'label' => 'No profile changes while a background verification is open', 'type' => 'boolean', 'group' => 'Profile changes', 'help' => ''],
                ['key' => 'directory.sections_visible', 'label' => 'Sections shown on a person\'s directory card', 'type' => 'multiselect', 'options_from' => 'directory_sections', 'group' => 'Social profile access', 'help' => 'None: name, role, team, location, manager and contact.'],
                ['key' => 'directory.sections_employee_may_hide', 'label' => 'Sections an employee may hide from colleagues', 'type' => 'multiselect', 'options_from' => 'directory_sections', 'group' => 'Social profile access', 'help' => ''],
                // HROne parity MS-1 (My space; page access per item stays with the role, CA-9).
                ['key' => 'myspace.hidden_items', 'label' => 'Items left out of My space', 'type' => 'multiselect', 'options_from' => 'myspace_items', 'searchable' => true, 'group' => 'My space', 'help' => 'Hiding an item does not remove access to its page.'],
            ],
            'policy_types' => ['general'],
            'links' => [
                ['label' => 'Organisation designer', 'target' => 'App\\Filament\\Pages\\OrganisationDesigner'],
                ['label' => 'Companies', 'target' => 'App\\Filament\\Resources\\Companies\\CompanyResource'],
                ['label' => 'Legal entities', 'target' => 'App\\Filament\\Resources\\LegalEntities\\LegalEntityResource'],
                ['label' => 'Establishments', 'target' => 'App\\Filament\\Resources\\Establishments\\EstablishmentResource'],
                ['label' => 'Business units', 'target' => 'App\\Filament\\Resources\\BusinessUnits\\BusinessUnitResource'],
                ['label' => 'Divisions', 'target' => 'App\\Filament\\Resources\\Divisions\\DivisionResource'],
                ['label' => 'Departments', 'target' => 'App\\Filament\\Resources\\Departments\\DepartmentResource'],
                ['label' => 'Teams', 'target' => 'App\\Filament\\Resources\\Teams\\TeamResource'],
                ['label' => 'Locations', 'target' => 'App\\Filament\\Resources\\Locations\\LocationResource'],
                // Data import DI-1: branch groupings, places, the organisation's own dimension and customers.
                ['label' => 'Regions', 'target' => 'App\\Filament\\Resources\\Regions\\RegionResource'],
                ['label' => 'Business regions', 'target' => 'App\\Filament\\Resources\\BusinessRegions\\BusinessRegionResource'],
                ['label' => 'Places (states, districts, cities)', 'target' => 'App\\Filament\\Resources\\GeoPlaces\\GeoPlaceResource'],
                ['label' => 'Dimension values', 'target' => 'App\\Filament\\Resources\\DimensionValues\\DimensionValueResource'],
                ['label' => 'Designations', 'target' => 'App\\Filament\\Resources\\Designations\\DesignationResource'],
                ['label' => 'Grades', 'target' => 'App\\Filament\\Resources\\Grades\\GradeResource'],
                ['label' => 'Levels', 'target' => 'App\\Filament\\Resources\\Levels\\LevelResource'],
                ['label' => 'Job families', 'target' => 'App\\Filament\\Resources\\JobFamilies\\JobFamilyResource'],
                ['label' => 'Cost centres', 'target' => 'App\\Filament\\Resources\\CostCentres\\CostCentreResource'],
                ['label' => 'Profit centres', 'target' => 'App\\Filament\\Resources\\ProfitCentres\\ProfitCentreResource'],
                ['label' => 'Employment types', 'target' => 'App\\Filament\\Resources\\EmploymentTypes\\EmploymentTypeResource'],
                ['label' => 'Employee categories', 'target' => 'App\\Filament\\Resources\\EmployeeCategories\\EmployeeCategoryResource'],
                ['label' => 'Work modes', 'target' => 'App\\Filament\\Resources\\WorkModes\\WorkModeResource'],
                ['label' => 'Employee code series', 'target' => 'App\\Filament\\Resources\\EmployeeCodeSeries\\EmployeeCodeSeriesResource'],
                ['label' => 'Number series (loans, letters, tickets, exits, alumni)', 'target' => 'App\\Filament\\Resources\\NumberSeries\\NumberSeriesResource'],
                ['label' => 'Document types', 'target' => 'App\\Filament\\Resources\\DocumentTypes\\DocumentTypeResource'],
                ['label' => 'Organisation contacts (HR, decision maker, technical admin)', 'target' => 'App\\Filament\\Resources\\OrganisationContacts\\OrganisationContactResource'],
                // HROne parity WO-15 (setup matrix 01 §1.33): the vendor master (suppliers, agencies, consultants).
                ['label' => 'Vendors', 'target' => 'App\\Filament\\Resources\\Vendors\\VendorResource'],
                ['label' => 'Qualifications and specialisations', 'target' => 'App\\Filament\\Resources\\Qualifications\\QualificationResource'],
                ['label' => 'Option lists (relationships, document categories)', 'target' => 'App\\Filament\\Resources\\OptionLists\\OptionListResource'],
                ['label' => 'Separation, transfer and blacklist reasons', 'target' => 'App\\Filament\\Resources\\WorkforceReasons\\WorkforceReasonResource'],
                ['label' => 'Skill proficiency scales', 'target' => 'App\\Filament\\Resources\\SkillScales\\SkillScaleResource'],
                ['label' => 'Statutory registrations (GSTIN, PF, ESI, PT …)', 'target' => 'App\\Filament\\Resources\\StatutoryRegistrations\\StatutoryRegistrationResource'],
                ['label' => 'Skills', 'target' => 'App\\Filament\\Resources\\Skills\\SkillResource'],
                ['label' => 'Custom fields', 'target' => 'App\\Filament\\Resources\\CustomFields\\CustomFieldResource'],
                ['label' => 'Forms', 'target' => 'App\\Filament\\Resources\\Forms\\FormResource'],
            ],
        ],

        'workforce' => [
            'label' => 'Workforce',
            'description' => '',
            'icon' => 'heroicon-o-user-group',
            'settings' => [
                ['key' => 'employee.joining.reminder_days', 'label' => 'Remind about joiners (days before joining)', 'type' => 'number', 'min' => 0, 'max' => 60],
                // HROne parity WO-4 (matrix 23 §23.3.1, §23.11 #18): upcoming joiners (each off = as before).
                ['key' => 'employee.joining.day_task', 'label' => 'List upcoming joiners in My tasks of HR on their joining day', 'type' => 'boolean',
                    'help' => ''],
                ['key' => 'employee.joining.profile_completion_mail', 'label' => 'HR may send upcoming joiners a profile-completion mail', 'type' => 'boolean',
                    'help' => 'Goes to the joiner\'s personal e-mail, only when HR sends it.'],
                // Employee intake: before "Mark as joined" (JoiningReadiness), for joiners from every channel.
                ['key' => 'employee.joining.require_verified_documents', 'label' => 'Mandatory onboarding documents must be verified before joining', 'type' => 'boolean', 'group' => 'Before joining'],
                ['key' => 'employee.joining.required_profile_sections', 'label' => 'Details needed before joining', 'type' => 'multiselect', 'options_from' => 'joiner_profile_sections', 'group' => 'Before joining'],
                ['key' => 'employee.joining.require_preboarding_tasks', 'label' => 'Mandatory preboarding tasks must be done before joining', 'type' => 'boolean', 'group' => 'Before joining'],
                ['key' => 'employee.joining.require_checked_details', 'label' => 'HR must check the details of joiners from recruitment before joining', 'type' => 'boolean', 'group' => 'Before joining'],
                ['key' => 'employee.joining.approval_workflow', 'label' => 'Joining approval', 'type' => 'select', 'options_from' => 'joining_workflows', 'group' => 'Before joining'],
                ['key' => 'employee.joining.approval_start', 'label' => 'Start joining approval', 'type' => 'select', 'options' => ['manual' => 'When HR requests it', 'on_create' => 'When the joiner is added'], 'group' => 'Before joining'],
                ['key' => 'employee.joining.preboarding_access', 'label' => 'Sign-in before joining', 'type' => 'select', 'options' => ['limited' => 'Pre-boarding pages only', 'full' => 'As their roles allow'], 'group' => 'Before joining'],
                ['key' => 'employee.probation.default_months', 'label' => 'Default probation (months)', 'type' => 'number', 'min' => 0, 'max' => 24],
                ['key' => 'employee.probation.reminder_days', 'label' => 'Remind before probation ends (days)', 'type' => 'number', 'min' => 0, 'max' => 90],
                // Fixed-term contracts (ContractExtensions, humiq:contracts:expiry-alerts).
                ['key' => 'employee.contract.extension_requires_approval', 'label' => 'Contract extensions need approval', 'type' => 'boolean', 'group' => 'Contracts', 'help' => ''],
                ['key' => 'employee.contract.expiry_alert_days', 'label' => 'Alert HR and the manager before a contract ends (days, 0 = never)', 'type' => 'number', 'min' => 0, 'max' => 180, 'group' => 'Contracts', 'help' => ''],
                // HCM programme (row B): promotion and manager change requests (EmploymentChanges), letters drafted on change (DraftChangeLetters).
                ['key' => 'employee.changes.without_workflow', 'label' => 'Promotions and manager changes without a workflow', 'type' => 'select', 'options' => ['approval' => 'HR approves', 'direct_for_hr' => 'Applied at once when HR asks'], 'group' => 'Promotions and transfers', 'help' => ''],
                ['key' => 'letters.draft_on_promotion', 'label' => 'Draft a promotion letter when a promotion is applied', 'type' => 'boolean', 'group' => 'Promotions and transfers', 'help' => ''],
                ['key' => 'letters.draft_on_salary_revision', 'label' => 'Draft a salary revision letter when a pay change is scheduled', 'type' => 'boolean', 'group' => 'Promotions and transfers', 'help' => ''],
                // Onboarding IT access (ItAccess): the systems IT access items list, and who sets them up.
                ['key' => 'onboarding.it_access.systems', 'label' => 'Systems IT sets up for joiners (one per line)', 'type' => 'textarea', 'max' => 2000, 'group' => 'IT access', 'help' => 'Never passwords: only that access was given.'],
                ['key' => 'onboarding.it_access.role', 'label' => 'IT access set up by', 'type' => 'roles', 'group' => 'IT access', 'help' => ''],
                ['key' => 'exit.notice_days', 'label' => 'Notice period (days)', 'type' => 'number', 'min' => 0, 'max' => 365],
                ['key' => 'exit.clearance_lead_days', 'label' => 'Start clearance (days before the last working day)', 'type' => 'number', 'min' => 0, 'max' => 90],
                ['key' => 'exit.end_access_after_last_day', 'label' => 'Sign-in ends after the last working day, even before the exit is completed', 'type' => 'boolean'],
                ['key' => 'exit.notice_recovery', 'label' => 'Recover unserved notice in full and final settlement', 'type' => 'boolean'],
                ['key' => 'exit.encashment_basis', 'label' => 'Leave encashment at exit is paid on', 'type' => 'select', 'options' => ['basic' => 'Basic', 'gross' => 'Gross']],
                ['key' => 'exit.it_clearance_role', 'label' => 'IT clearance by', 'type' => 'roles'],
                ['key' => 'exit.finance_clearance_role', 'label' => 'Finance clearance by', 'type' => 'roles'],
                ['key' => 'exit.hr_clearance_role', 'label' => 'HR clearance by', 'type' => 'roles'],
                // HROne parity WO-13 (§23.7.1 #14, §23.11 letter tasks).
                ['key' => 'letters.email.enabled', 'label' => 'Issued letters can be e-mailed to the employee (the letter attached)', 'type' => 'boolean',
                    'help' => 'Copies may go to colleagues or typed addresses.'],
                ['key' => 'letters.tasks.issue_queue', 'label' => 'List letters ready to issue in My tasks of people who issue letters', 'type' => 'boolean',
                    'help' => ''],
                // HROne parity WO-11 (matrix 23 §23.6): the separation desk's switches (each off = as before).
                ['key' => 'exit.resignation.requires_acceptance', 'label' => 'Resignations are accepted (or not) by HR', 'type' => 'boolean', 'group' => 'Separation',
                    'help' => 'On: an exit completes only once the resignation is accepted.'],
                ['key' => 'exit.withdrawal.requires_approval', 'label' => 'Withdrawing a resignation needs approval', 'type' => 'boolean', 'group' => 'Separation',
                    'help' => ''],
                // Audit finding C7: notice buy-outs and waivers wait in the Approval Center (off: in force at once).
                ['key' => 'exit.notice_decision.requires_approval', 'label' => 'Notice buy-outs and waivers need approval', 'type' => 'boolean', 'group' => 'Separation',
                    'help' => ''],
                ['key' => 'exit.clearance.my_tasks', 'label' => 'List clearance stages and exits ready to complete in My tasks', 'type' => 'boolean', 'group' => 'Separation',
                    'help' => ''],
                // Alumni feedback (AlumniFeedbacks): asked from the alumni portal; questions from the "Alumni feedback" template.
                ['key' => 'alumni.feedback.enabled', 'label' => 'Alumni can give feedback from the alumni portal', 'type' => 'boolean', 'group' => 'Alumni', 'help' => ''],
                ['key' => 'alumni.feedback.every_days', 'label' => 'Alumni can give feedback again after (days, 0 = once)', 'type' => 'number', 'min' => 0, 'max' => 1825, 'group' => 'Alumni', 'help' => ''],
                // Capability matrix row J: internal openings (InternalMobilityAccess).
                ['key' => 'career.internal_openings.manager_informed', 'label' => 'Tell the applicant\'s manager about an internal application', 'type' => 'boolean', 'group' => 'Internal openings',
                    'help' => 'The manager can then see the application.'],
            ],
            'policy_types' => ['exit', 'confirmation', 'transfer', 'employment_data'],
            'links' => [
                ['label' => 'Confirmation reviews', 'target' => 'App\\Filament\\Resources\\ConfirmationReviews\\ConfirmationReviewResource'],
                ['label' => 'Transfer requests', 'target' => 'App\\Filament\\Resources\\TransferRequests\\TransferRequestResource'],
                ['label' => 'Contracts (fixed-term and agency)', 'target' => 'App\\Filament\\Resources\\EmployeeContracts\\EmployeeContractResource'],
                ['label' => 'Workforce reasons', 'target' => 'App\\Filament\\Resources\\WorkforceReasons\\WorkforceReasonResource'],
                ['label' => 'Clearance checklists', 'target' => 'App\\Filament\\Resources\\ClearanceChecklists\\ClearanceChecklistResource'],
                // HROne parity WO-11: one row per clearance stage of every leaver.
                ['label' => 'Clearances (stages of every leaver)', 'target' => 'App\\Filament\\Resources\\ExitClearances\\ExitClearanceResource'],
                ['label' => 'Onboarding templates and induction programmes', 'target' => 'App\\Filament\\Resources\\OnboardingTemplates\\OnboardingTemplateResource'],
                // HROne setup parity P13 / 08.6: feedback templates and question banks, transfer allowances.
                ['label' => 'Feedback templates (exit interviews, confirmation, probation, induction, alumni)', 'target' => 'App\\Filament\\Resources\\FeedbackTemplates\\FeedbackTemplateResource'],
                ['label' => 'Question banks', 'target' => 'App\\Filament\\Resources\\QuestionBanks\\QuestionBankResource'],
                ['label' => 'Transfer allowances (pay components marked as transfer allowance)', 'target' => 'App\\Filament\\Resources\\SalaryComponents\\SalaryComponentResource'],
                ['label' => 'Letter templates', 'target' => 'App\\Filament\\Resources\\LetterTemplates\\LetterTemplateResource'],
                ['label' => 'Letter signatories', 'target' => 'App\\Filament\\Resources\\LetterSignatories\\LetterSignatoryResource'],
                ['label' => 'Letter schedules', 'target' => 'App\\Filament\\Resources\\LetterSchedules\\LetterScheduleResource'],
                ['label' => 'Positions', 'target' => 'App\\Filament\\Resources\\Positions\\PositionResource'],
                ['label' => 'Internal openings', 'target' => 'App\\Filament\\Resources\\InternalOpenings\\InternalOpeningResource'],
                // HROne parity WO-15: people outside the workforce who may sign in.
                ['label' => 'Business partners', 'target' => 'App\\Filament\\Resources\\BusinessPartners\\BusinessPartnerResource'],
            ],
        ],

        'time_office' => [
            'label' => 'Time office',
            'description' => '',
            'icon' => 'heroicon-o-clock',
            'settings' => [
                ['key' => 'attendance.process_on_punch', 'label' => 'Recalculate the day as soon as a punch arrives', 'type' => 'boolean'],
                ['key' => 'attendance.punch_window_hours', 'label' => 'Punch window around a shift (hours)', 'type' => 'number', 'min' => 1, 'max' => 12, 'help' => ''],
                ['key' => 'attendance.regularisation.window_days', 'label' => 'Regularisation allowed up to (days back)', 'type' => 'number', 'min' => 0, 'max' => 90, 'help' => 'Used when the attendance policy sets no window.'],
                ['key' => 'attendance.allow_corrections_after_lock', 'label' => 'Allow corrections after payroll is finalised (as attendance arrears)', 'type' => 'boolean', 'help' => 'Locked days stay as paid, the difference becomes an arrear.'],
                ['key' => 'attendance.holiday_year_basis', 'label' => 'Holiday calendar year (restricted-holiday quotas)', 'type' => 'select', 'options' => ['calendar' => 'Calendar year', 'financial' => 'Financial year']],
                ['key' => 'attendance.requests_after_benefits', 'label' => 'Employees can apply AR, on duty and short leave after overtime or comp-off is generated for the day', 'type' => 'boolean'],
                ['key' => 'attendance.half_day_holidays', 'label' => 'Half-day holidays are off for one half only', 'type' => 'boolean', 'help' => 'Off: a half-day holiday is a full holiday.'],
                // HCM programme: who a manager's team attendance register lists (TeamAttendanceRegister).
                ['key' => 'attendance.team_register.indirect', 'label' => 'Team attendance register lists everyone below the manager', 'type' => 'boolean', 'help' => 'Off: direct reports only.'],
                ['key' => 'attendance.sandwich_rule', 'label' => 'Sandwich rule: off days between two absent days are absent', 'type' => 'select', 'options' => ['none' => 'Not applied', 'weekly_off' => 'Weekly offs', 'weekly_off_and_holiday' => 'Weekly offs and holidays'], 'help' => 'Absent includes leave without pay.'],
                // HROne parity TX-3: Run attendance — close and reopen attendance months, bulk apply leave on absences.
                ['key' => 'attendance.month_close.enabled', 'label' => 'HR closes attendance months (Run attendance)', 'type' => 'boolean', 'help' => 'On: a closed month refuses requests, overrides and uploads.'],
                ['key' => 'attendance.close_requires_no_pending', 'label' => 'A month closes only when no request on its days is waiting for a decision', 'type' => 'boolean', 'help' => ''],
                ['key' => 'attendance.bulk_apply_leave', 'label' => 'HR may apply leave in bulk on absent days (Run attendance)', 'type' => 'boolean', 'help' => ''],
                // HROne parity TX-4 (TIM-2): paid-day adjustments on the Paid days screen.
                ['key' => 'attendance.paid_day_adjustments.enabled', 'label' => 'HR may adjust paid days for an attendance month (Paid days)', 'type' => 'boolean', 'help' => 'On: payroll uses the paid days HR sets.'],
                // HROne parity TX-7: the team option for punches (team profile "Add punch" / "Delete punch").
                ['key' => 'team.punch_edit', 'label' => 'Managers may add and exclude punches of their team (day details)', 'type' => 'boolean', 'help' => 'Managers give a reason and never change their own punches.'],
                // HROne parity TX-12: holiday changes for chosen employees (Manage holiday) — back-dating limit and the team option.
                ['key' => 'attendance.holiday_change_backdate_months', 'label' => 'Holiday changes for chosen employees: months back HR may still change', 'type' => 'number', 'min' => 0, 'max' => 24, 'help' => '0: only from the first day of this month.'],
                ['key' => 'team.holiday_assign', 'label' => 'Managers may change holidays of their team (Holiday changes)', 'type' => 'boolean', 'help' => 'Managers never change their own holidays.'],
            ],
            'policy_types' => ['attendance', 'work_schedule', 'overtime', 'short_leave', 'time_office', 'checkin'],
            'links' => [
                ['label' => 'Shifts', 'target' => 'App\\Filament\\Resources\\Shifts\\ShiftResource'],
                ['label' => 'Work schedules and weekly offs', 'target' => 'App\\Filament\\Resources\\WorkSchedules\\WorkScheduleResource'],
                ['label' => 'Shift roster', 'target' => 'App\\Filament\\Resources\\ShiftOverrides\\ShiftOverrideResource'],
                // HROne parity TX-5: employees × days of the resolved shift; assign a shift for a range.
                ['label' => 'Roster board (assign shifts and weekly offs)', 'target' => 'App\\Filament\\Pages\\RosterBoard'],
                ['label' => 'Run attendance (attendance month desk)', 'target' => 'App\\Filament\\Pages\\RunAttendance'],
                // HROne parity TX-6: a range of days for chosen employees, the whole day or each half.
                ['label' => 'Change attendance status (range of days, by half)', 'target' => 'App\\Filament\\Pages\\AttendanceStatusChange'],
                ['label' => 'Paid days (register and paid-day adjustments)', 'target' => 'App\\Filament\\Pages\\PaidDays'],
                // HROne parity TX-12: Manage holiday — assign, remove or replace holidays for chosen employees.
                ['label' => 'Holiday changes (assign, remove or replace for chosen employees)', 'target' => 'App\\Filament\\Pages\\HolidayChanges'],
                ['label' => 'Holiday calendars', 'target' => 'App\\Filament\\Resources\\HolidayCalendars\\HolidayCalendarResource'],
                ['label' => 'Geo work locations', 'target' => 'App\\Filament\\Resources\\GeoFences\\GeoFenceResource'],
                ['label' => 'Check-in devices', 'target' => 'App\\Filament\\Resources\\EmployeeDevices\\EmployeeDeviceResource'],
                ['label' => 'Biometric devices', 'target' => 'App\\Filament\\Resources\\AttendanceDevices\\AttendanceDeviceResource'],
                ['label' => 'Time office uploads (roster, geo locations, overtime, day overrides)', 'target' => 'App\\Filament\\Resources\\TimeOfficeImports\\TimeOfficeImportResource'],
            ],
        ],

        'leave' => [
            'label' => 'Leave',
            'description' => '',
            'icon' => 'heroicon-o-calendar-days',
            'settings' => [
                ['key' => 'leave.block_on_present_day', 'label' => 'Refuse leave for a day attendance shows as present', 'type' => 'boolean'],
                ['key' => 'leave.year_start_month', 'label' => 'Leave year starts in', 'type' => 'select', 'options' => [1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December']],
                ['key' => 'leave.donation.allowed_types', 'label' => 'Leave types colleagues may donate', 'type' => 'multiselect', 'options_from' => 'leave_types'],
                ['key' => 'leave.donation.max_days_per_year', 'label' => 'Most a donor gives per year (days, 0 = no limit)', 'type' => 'number', 'min' => 0, 'max' => 365],
                // HROne parity TX-8a: the time office desk's carry-forward reminder.
                ['key' => 'leave.carry_forward_alert_days', 'label' => 'Remind HR to carry forward leaves this many days before the leave year ends (0 = no reminder)', 'type' => 'number', 'min' => 0, 'max' => 90],
            ],
            'policy_types' => ['leave'],
            'links' => [
                ['label' => 'Leave types', 'target' => 'App\\Filament\\Resources\\LeaveTypes\\LeaveTypeResource'],
                ['label' => 'Carry forward leaves (year end)', 'target' => 'App\\Filament\\Pages\\LeaveCarryForward'],
                ['label' => 'Leave uploads (opening balances, history)', 'target' => 'App\\Filament\\Resources\\TimeOfficeImports\\TimeOfficeImportResource'],
            ],
        ],

        'payroll' => [
            'label' => 'Payroll',
            'description' => '',
            'icon' => 'heroicon-o-banknotes',
            'settings' => [
                ['key' => 'payroll.lop_from_attendance', 'group' => 'Payroll run', 'label' => 'Take loss of pay from attendance', 'type' => 'boolean'],
                // Data import DI-1 (decision D2): the journal voucher (JV) of a finalized run; ledgers are the JV codes.
                ['key' => 'payroll.jv.segment', 'group' => 'Bank and accounts', 'label' => 'Split the payroll journal voucher by', 'type' => 'select', 'options' => ['none' => 'No split', 'company' => 'Company', 'location' => 'Branch (or sub branch)', 'business_unit' => 'Business unit', 'department' => 'Department (or sub department)', 'designation' => 'Designation', 'grade' => 'Grade', 'level' => 'Level', 'region' => 'Region of the branch', 'dimension' => "The organisation's own dimension", 'employee' => 'Employee'], 'help' => 'Uses the segment\'s JV code, or its own code if none.'],
                ['key' => 'payroll.jv.net_pay_account', 'group' => 'Bank and accounts', 'label' => 'Account net pay is credited to', 'type' => 'text', 'max' => 64, 'help' => 'Blank: NET_PAY.'],
                ['key' => 'payroll.proration_basis', 'group' => 'Payroll run', 'label' => 'Prorate pay on', 'type' => 'select', 'options' => ['calendar_days' => 'Calendar days', 'working_days' => 'Working days', 'fixed_days' => 'A fixed number of days']],
                ['key' => 'payroll.proration_fixed_days', 'group' => 'Payroll run', 'label' => 'Fixed days in a month (when prorating on fixed days)', 'type' => 'number', 'min' => 1, 'max' => 31],
                ['key' => 'payroll.negative_net_policy', 'group' => 'Payroll run', 'label' => 'When net pay comes out negative', 'type' => 'select', 'options' => ['block' => 'Stop the entry for review', 'allow' => 'Allow it']],
                ['key' => 'payroll.whole_amounts', 'group' => 'Payroll run', 'label' => 'Pay every salary component in whole rupees', 'type' => 'boolean'],
                ['key' => 'payroll.adjustments.require_approval', 'group' => 'Payroll run', 'label' => 'Payroll adjustments need approval', 'type' => 'boolean'],
                ['key' => 'payroll.arrears.back_dated', 'group' => 'Payroll run', 'label' => 'Pay arrears when a salary is assigned or revised from a month already paid', 'type' => 'boolean', 'help' => 'Paid or recovered in the next open month, refused when off.'],
                ['key' => 'payroll.payslip.prefix', 'group' => 'Payslips', 'label' => 'Payslip number prefix', 'type' => 'text', 'max' => 10],
                ['key' => 'payroll.payslip.pdf_password', 'group' => 'Payslips', 'label' => 'Protect payslip PDFs with a password', 'type' => 'boolean', 'help' => 'First 4 letters of the name in capitals, then last 4 of the PAN, else of the code.'],
                ['key' => 'payroll.encashment_basis', 'group' => 'Leave encashment and bonus', 'label' => 'Leave encashment is paid on', 'type' => 'select', 'options' => ['basic' => 'Basic', 'basic_da' => 'Basic + DA', 'gross' => 'Gross']],
                ['key' => 'payroll.encashment_divisor', 'group' => 'Leave encashment and bonus', 'label' => 'Days in a month for a day of encashment', 'type' => 'number', 'min' => 1, 'max' => 31],
                // HROne parity PO-8: "Encash leaves" batches made by HR.
                ['key' => 'payroll.encashment.batch_approval', 'group' => 'Payroll run', 'label' => 'Leave encashment batches need another person\'s approval', 'type' => 'boolean', 'help' => ''],
                ['key' => 'payroll.claims.attachment_required', 'group' => 'Reimbursements', 'label' => 'Reimbursement claims need bill attachments', 'type' => 'boolean'],
                ['key' => 'payroll.claims.allow_beyond_balance', 'group' => 'Reimbursements', 'label' => 'Allow claims beyond the balance built up so far', 'type' => 'boolean'],
                // Owner, 2026-12-07: four people (default) or two for salary changes, pay review cycles and salary uploads.
                ['key' => 'compensation.approval_people', 'group' => 'Salary changes', 'label' => 'People needed to change pay', 'type' => 'select', 'options' => [4 => 'Four: preparer, reviewer, approver and executor', 2 => 'Two: preparer, and another person who reviews, approves and executes'], 'help' => 'Salary changes, pay review cycles and salary uploads.'],
                ['key' => 'compensation.self_service', 'group' => 'Employees\' view of pay', 'label' => 'Employees see their own approved compensation', 'type' => 'boolean'],
                ['key' => 'compensation.self_service.show_history', 'group' => 'Employees\' view of pay', 'label' => 'My compensation: show earlier and scheduled compensation', 'type' => 'boolean'],
                ['key' => 'compensation.self_service.show_net_take_home', 'group' => 'Employees\' view of pay', 'label' => 'My compensation: show the net pay of the latest payslip', 'type' => 'boolean'],
                ['key' => 'compensation.self_service.show_wage_split', 'group' => 'Employees\' view of pay', 'label' => 'My compensation: show wages and exclusions', 'type' => 'boolean'],
                ['key' => 'compensation.self_service.show_perquisites', 'group' => 'Employees\' view of pay', 'label' => 'My compensation: show perquisites', 'type' => 'boolean'],
                ['key' => 'compensation.self_service.show_insight', 'group' => 'Employees\' view of pay', 'label' => 'My compensation: show the change at each revision', 'type' => 'boolean'],
                // HROne parity MS-9: statutory details and pay mode on My compensation; the password asked before pay pages.
                ['key' => 'compensation.self_service.show_statutory', 'group' => 'Employees\' view of pay', 'label' => 'My compensation: show statutory details (PF, ESI, professional tax, LWF, tax regime)', 'type' => 'boolean'],
                ['key' => 'compensation.self_service.show_pay_mode', 'group' => 'Employees\' view of pay', 'label' => 'My compensation: show how salary is paid (bank transfer, cash, cheque)', 'type' => 'boolean', 'help' => 'Hidden when the Bank section is not shown to employees.'],
                ['key' => 'compensation.self_service.confirm_password', 'group' => 'Employees\' view of pay', 'label' => 'Ask for the password again before My compensation, My payslips and My salary YTD', 'type' => 'boolean', 'help' => 'Remembered for 15 minutes.'],
                ['key' => 'payroll.payslip.password_help', 'group' => 'Payslips', 'label' => 'Help text on My payslips (e.g. how to open a protected payslip file)', 'type' => 'textarea', 'max' => 500, 'help' => ''],
                ['key' => 'payroll.tax.declaration_from', 'group' => 'Income tax', 'label' => 'Employees can change tax declarations from', 'type' => 'date', 'help' => ''],
                ['key' => 'payroll.tax.declaration_to', 'group' => 'Income tax', 'label' => 'Employees can change tax declarations until', 'type' => 'date', 'help' => 'Blank: no end date.'],
                ['key' => 'payroll.tax.proof_from', 'group' => 'Income tax', 'label' => 'Employees can submit investment proofs from', 'type' => 'date'],
                ['key' => 'payroll.tax.proof_to', 'group' => 'Income tax', 'label' => 'Employees can submit investment proofs until', 'type' => 'date'],
                ['key' => 'payroll.tax.verified_proofs_from', 'group' => 'Income tax', 'label' => 'From salaries paid on, TDS counts only verified proofs', 'type' => 'date', 'help' => 'Blank: TDS keeps using declared amounts all year.'],
                // Data import DI-4 (decision): bills behind reimbursements paid with salary every month.
                ['key' => 'payroll.reimbursement.bills_from', 'group' => 'Reimbursements', 'label' => 'From salaries paid on, monthly reimbursements are taxable beyond their bills', 'type' => 'date', 'help' => 'Blank: these reimbursements stay tax-free whatever the bills.'],
                ['key' => 'payroll.tax.regime_locked_after_submit', 'group' => 'Income tax', 'label' => 'Employees cannot change the tax regime once submitted', 'type' => 'boolean'],
                ['key' => 'payroll.tax.landlord_pan_required', 'group' => 'Income tax', 'label' => 'Every landlord’s PAN is required for rent', 'type' => 'boolean'],
                ['key' => 'payroll.tax.declaration_day_from', 'group' => 'Income tax', 'label' => 'Employees can change declarations from day (of each month)', 'type' => 'number', 'min' => 1, 'max' => 31, 'nullable' => true, 'help' => 'With the day below; blank means every day.'],
                ['key' => 'payroll.tax.declaration_day_to', 'group' => 'Income tax', 'label' => 'Employees can change declarations until day (of each month)', 'type' => 'number', 'min' => 1, 'max' => 31, 'nullable' => true],
                ['key' => 'payroll.tax.payroll_may_edit', 'group' => 'Income tax', 'label' => 'Payroll can edit an employee\'s submitted declaration', 'type' => 'boolean', 'help' => 'Off: payroll verifies or sends it back only.'],
                ['key' => 'payroll.tax.form12bb_visibility', 'group' => 'Income tax', 'label' => 'Employees can print Form 12BB', 'type' => 'select', 'options' => ['always' => 'Always', 'after_submit' => 'After submitting', 'never' => 'Never']],
                ['key' => 'payroll.tax.show_estimator', 'group' => 'Income tax', 'label' => 'Show a tax estimate per regime on the declaration', 'type' => 'boolean'],
                ['key' => 'payroll.tax.form16_self_service', 'group' => 'Income tax', 'label' => 'Employees see their own TDS certificates (Form 16 / 130)', 'type' => 'boolean'],
                ['key' => 'payroll.claims.new_regime_bills', 'group' => 'Reimbursements', 'label' => 'Reimbursement bills from employees in the new regime', 'type' => 'select', 'options' => ['allow' => 'Accept them', 'block' => 'Refuse them']],
                ['key' => 'payroll.tax.max_landlords', 'group' => 'Income tax', 'label' => 'Landlords allowed per rent declaration', 'type' => 'number', 'min' => 1, 'max' => 5],
                // HROne setup parity BP-9: claims, variable pay schedule.
                ['key' => 'payroll.claims.one_open_per_component', 'group' => 'Reimbursements', 'label' => 'Only one open claim per reimbursement at a time', 'type' => 'boolean', 'help' => ''],
                ['key' => 'payroll.claims.not_above_bills', 'group' => 'Reimbursements', 'label' => 'A claim can never be more than its bills', 'type' => 'boolean', 'help' => ''],
                ['key' => 'payroll.claims.reminder_task', 'group' => 'Reimbursements', 'label' => 'Remind employees to claim their reimbursement balance', 'type' => 'select', 'options' => ['off' => 'Never', 'monthly' => 'Every month', 'quarter_end' => 'In the last month of each quarter', 'year_end' => 'In the last month of the financial year']],
                ['key' => 'payroll.variable.task_day', 'group' => 'Variable pay', 'label' => 'Day of the month managers are asked for planned variable pay', 'type' => 'number', 'min' => 0, 'max' => 28, 'help' => '0: never. Uses the variable pay plans.'],
                // HROne parity PO-4: HROne's payroll scheduler ("Schedule payroll for … on").
                // HROne parity PO-22: the employer's bonus percentage (HROne "Bonus percentage"); every statutory bonus figure
                // (ceilings, minimum and maximum rate, minimum amount, minimum days) comes from the BONUS rule version.
                ['key' => 'payroll.bonus.percent', 'group' => 'Leave encashment and bonus', 'label' => 'Statutory bonus percentage paid by the organisation', 'type' => 'number', 'min' => 0, 'max' => 100, 'nullable' => true, 'help' => 'Blank: the minimum rate of the BONUS rule.'],
                // Streamline S2: the guided payroll run.
                ['key' => 'payroll.payslips.release', 'group' => 'Payslips', 'label' => 'When employees see their payslips', 'type' => 'select', 'options' => ['manual' => 'When payroll publishes them, after closing the month', 'at_close' => 'As soon as the month closes'], 'help' => ''],
                ['key' => 'payroll.run.attendance_first', 'group' => 'Payroll run', 'label' => 'Run payroll only after the month\'s attendance is processed', 'type' => 'boolean', 'help' => 'With month close on, the month must also be closed.'],
                ['key' => 'payroll.run.checklist_required', 'group' => 'Payroll run', 'label' => 'Tick every pre-payroll check before running payroll', 'type' => 'boolean', 'help' => 'A tick lapses when what it counted changes.'],
                ['key' => 'payroll.auto_calculate_day', 'group' => 'Payroll run', 'label' => 'Day of the month open payroll runs are recalculated automatically', 'type' => 'number', 'min' => 0, 'max' => 31, 'help' => '0: never, and approved runs are not touched.'],
                ['key' => 'compensation.self_service.show_variable_plan', 'group' => 'Employees\' view of pay', 'label' => 'My compensation: show the variable pay schedule', 'type' => 'boolean'],
                // HROne setup parity BP-13: salary bank and pay modes.
                ['key' => 'payroll.pay_modes', 'group' => 'Bank and accounts', 'label' => 'Pay modes in use', 'type' => 'multiselect', 'options' => ['online_transfer' => 'Bank transfer', 'cash' => 'Cash', 'cheque' => 'Cheque'], 'help' => 'Employees with no pay mode are paid by bank transfer.'],
                ['key' => 'payroll.bank.show_ifsc_branch', 'group' => 'Bank and accounts', 'label' => 'Show the IFSC and branch of employees\' bank accounts (to HR, and to the employee on My profile)', 'type' => 'boolean'],
                // Salary payment reconciliation (decision D42).
                ['key' => 'payroll.payments.separate_duties', 'group' => 'Bank and accounts', 'label' => 'The person who closes payroll cannot record its payments', 'type' => 'boolean'],
            ],
            'policy_types' => ['loan'],
            'links' => [
                ['label' => 'Pay cycle', 'target' => 'App\\Filament\\Pages\\PayCyclePage'],
                ['label' => 'Payslip designs', 'target' => 'App\\Filament\\Pages\\PayslipDesignsPage'],
                ['label' => 'Loans and advances', 'target' => 'App\\Filament\\Resources\\Loans\\LoanResource'],
                ['label' => 'Variable pay', 'target' => 'App\\Filament\\Resources\\VariablePayRequests\\VariablePayRequestResource'],
                ['label' => 'Salary holds', 'target' => 'App\\Filament\\Resources\\SalaryHolds\\SalaryHoldResource'],
                ['label' => 'Variable pay plans', 'target' => 'App\\Filament\\Resources\\VariablePayPlans\\VariablePayPlanResource'],
                ['label' => 'Payment banks', 'target' => 'App\\Filament\\Resources\\CompanyBankAccounts\\CompanyBankAccountResource'],
                ['label' => 'Bank file layouts', 'target' => 'App\\Filament\\Resources\\BankFileLayouts\\BankFileLayoutResource'],
                ['label' => 'Payment modes', 'target' => 'App\\Filament\\Resources\\EmployeePaymentModes\\EmployeePaymentModeResource'],
                ['label' => 'Bank account number rules', 'target' => 'App\\Filament\\Resources\\BankAccountRules\\BankAccountRuleResource'],
                ['label' => 'Reimbursement claims', 'target' => 'App\\Filament\\Resources\\ReimbursementClaims\\ReimbursementClaimResource'],
                ['label' => 'Perquisites and other income', 'target' => 'App\\Filament\\Resources\\TaxIncomeEntries\\TaxIncomeEntryResource'],
                ['label' => 'Reimbursement bills (pay by default)', 'target' => 'App\\Filament\\Resources\\ReimbursementBills\\ReimbursementBillResource'],
                ['label' => 'Statutory overrides', 'target' => 'App\\Filament\\Resources\\StatutoryOverrides\\StatutoryOverrideResource'],
                ['label' => 'PF options (VPF)', 'target' => 'App\\Filament\\Resources\\PfOptions\\PfOptionResource'],
                ['label' => 'Tax declarations', 'target' => 'App\\Filament\\Resources\\TaxDeclarations\\TaxDeclarationResource'],
                ['label' => 'TDS investment proofs', 'target' => 'App\\Filament\\Resources\\TdsInvestments\\TdsInvestmentResource'],
                ['label' => 'Salary components', 'target' => 'App\\Filament\\Resources\\SalaryComponents\\SalaryComponentResource'],
                ['label' => 'Salary structures', 'target' => 'App\\Filament\\Resources\\SalaryStructures\\SalaryStructureResource'],
                ['label' => 'Compensation ranges', 'target' => 'App\\Filament\\Resources\\CompensationRanges\\CompensationRangeResource'],
                ['label' => 'Statutory profiles', 'target' => 'App\\Filament\\Resources\\EstablishmentStatutoryProfiles\\EstablishmentStatutoryProfileResource'],
                ['label' => 'Company statutory profiles (older setup)', 'target' => 'App\\Filament\\Resources\\StatutoryProfiles\\StatutoryProfileResource'],
                ['label' => 'Statutory registrations', 'target' => 'App\\Filament\\Resources\\StatutoryRegistrations\\StatutoryRegistrationResource'],
                ['label' => 'TDS profiles', 'target' => 'App\\Filament\\Resources\\TdsProfiles\\TdsProfileResource'],
            ],
        ],

        // HROne setup parity EX-A/EX-B (Expense). Settings are added here as the expense packages start reading them.
        'expense' => [
            'label' => 'Expense',
            'description' => '',
            'icon' => 'heroicon-o-receipt-percent',
            'settings' => [
                ['key' => 'expense.year_start_month', 'group' => 'Expense', 'label' => 'Yearly, half-yearly and quarterly expense limits and claim frequencies count from', 'type' => 'select',
                    'options' => [1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'],
                    'help' => 'April follows the Indian financial year.'],
                ['key' => 'expense.expiry.period', 'group' => 'Expense', 'label' => 'Expense expiry period (0 = expenses never expire)', 'type' => 'number', 'min' => 0, 'max' => 1000,
                    'help' => 'Expired expenses can no longer be claimed.'],
                ['key' => 'expense.expiry.unit', 'group' => 'Expense', 'label' => 'Expiry period in', 'type' => 'select', 'options' => ['days' => 'Days', 'months' => 'Months']],
                ['key' => 'expense.expiry.based_on', 'group' => 'Expense', 'label' => 'Expiry counted from', 'type' => 'select',
                    'options' => ['expense_date' => 'The expense date', 'month_end' => 'The end of the expense month', 'financial_year_end' => 'The end of the expense year']],
                ['key' => 'expense.report_window.enabled', 'group' => 'Expense', 'label' => 'Do you want an expense report submission window?', 'type' => 'boolean',
                    'help' => ''],
                ['key' => 'expense.report_window.first_from', 'group' => 'Expense', 'label' => 'Submission window: from day', 'type' => 'number', 'min' => 1, 'max' => 31],
                ['key' => 'expense.report_window.first_to', 'group' => 'Expense', 'label' => 'Submission window: to day (cut to the month\'s last day)', 'type' => 'number', 'min' => 1, 'max' => 31],
                ['key' => 'expense.report_window.second_enabled', 'group' => 'Expense', 'label' => 'Do you have more than one expense processing cycle?', 'type' => 'boolean'],
                ['key' => 'expense.report_window.second_from', 'group' => 'Expense', 'label' => 'Second cycle: from day', 'type' => 'number', 'min' => 1, 'max' => 31],
                ['key' => 'expense.report_window.second_to', 'group' => 'Expense', 'label' => 'Second cycle: to day', 'type' => 'number', 'min' => 1, 'max' => 31],
                ['key' => 'expense.report.multiple_months', 'group' => 'Expense', 'label' => 'Allow expenses of several months in one report?', 'type' => 'boolean'],
                ['key' => 'expense.report.mixed_workflow_groups', 'group' => 'Expense', 'label' => 'Allow expenses of several workflow groups (categories / expense groups) in one report?', 'type' => 'boolean',
                    'help' => 'Yes: the report is split into one approval per group.'],
                ['key' => 'expense.duplicates.check', 'group' => 'Expense', 'label' => 'Check duplicate receipts?', 'type' => 'boolean',
                    'help' => 'The same file is refused, a close match is flagged.'],
                ['key' => 'expense.duplicates.threshold_percent', 'group' => 'Expense', 'label' => 'Duplicate threshold percentage', 'type' => 'number', 'min' => 1, 'max' => 100],
                ['key' => 'expense.duplicates.same_invoice_number', 'group' => 'Expense', 'label' => 'The same invoice number from the same merchant', 'type' => 'select',
                    'options' => ['refuse' => 'Refuse the expense', 'flag' => 'Allow, flagged for the approver', 'allow' => 'Allow']],
                ['key' => 'expense.mileage.distance_editable', 'group' => 'Expense', 'label' => 'Allow employees to edit a travel distance worked out from the odometer or a map?', 'type' => 'boolean'],
                ['key' => 'expense.mileage.distance_source', 'group' => 'Expense', 'label' => 'Mileage distance', 'type' => 'select',
                    'options' => ['manual' => 'Typed in by the employee', 'map' => 'Calculated on a map (needs a maps provider; typed in until one is connected)']],
                ['key' => 'expense.mileage.map_edit_allowed', 'group' => 'Expense', 'label' => 'Allow editing the distance calculated on the map?', 'type' => 'boolean'],
                ['key' => 'expense.mileage.map_edit_tolerance_percent', 'group' => 'Expense', 'label' => 'How much extra percentage do you want to allow over the map distance?', 'type' => 'number', 'min' => 0, 'max' => 100,
                    'help' => 'Beyond it the expense is exceptional, or refused.'],
                ['key' => 'expense.payment.show_to_employee', 'group' => 'Expense', 'label' => 'Show expense payment details to the employee?', 'type' => 'boolean'],
                ['key' => 'expense.report.cover_letter', 'group' => 'Expense', 'label' => 'Allow expense cover letter download?', 'type' => 'boolean',
                    'help' => ''],
                // HROne parity XO-3 (owner decision D-XO7).
                ['key' => 'expense.review.suspect_button', 'group' => 'Expense', 'label' => 'Show the "Suspected" decision to expense approvers?', 'type' => 'boolean',
                    'help' => 'Suspected expenses are held at 0 until decided.'],
                // HROne parity XO-5 (owner decision D-XO8 / EXP-14).
                ['key' => 'expense.advance.partial_dispense', 'group' => 'Expense', 'label' => 'Allow dispensing an expense advance in several payouts?', 'type' => 'boolean',
                    'help' => 'A rest never paid out lapses once the advance is settled.'],
                ['key' => 'expense.payment.step_required', 'group' => 'Expense', 'label' => 'Is a payment step required after final approval?', 'type' => 'boolean',
                    'help' => 'No: approved reports go straight to the next payroll.'],
                ['key' => 'expense.exit.pending_reports', 'group' => 'Expense', 'label' => 'Expense reports still waiting for approval when an employee leaves', 'type' => 'select',
                    'options' => ['ignore' => 'Do not hold the finance clearance', 'block' => 'Hold the finance clearance until they are decided'],
                    'help' => 'Approved reports are paid and advances recovered at settlement.'],
                ['key' => 'expense.workflow.split_by', 'group' => 'Workflow', 'label' => 'Expense report approval', 'type' => 'select',
                    'options' => ['none' => 'No, all expense categories / expense groups have the same workflow', 'category' => 'By expense category', 'group' => 'By expense group']],
                ['key' => 'expense.workflow.split_scope', 'group' => 'Workflow', 'label' => 'Which categories or groups have their own workflow', 'type' => 'select',
                    'options' => ['all' => 'Yes, every category (group) has its own workflow', 'listed' => 'Only the categories (groups) listed below']],
                ['key' => 'expense.workflow.exclusive_categories', 'group' => 'Workflow', 'label' => 'Expense categories with an exclusive workflow', 'type' => 'multiselect', 'options_from' => 'expense_categories'],
                ['key' => 'expense.workflow.exclusive_groups', 'group' => 'Workflow', 'label' => 'Expense groups with an exclusive workflow', 'type' => 'multiselect', 'options_from' => 'expense_groups'],
                ['key' => 'expense.exceptional.enabled', 'group' => 'Exceptional expense', 'label' => 'Do you want to allow exceptional expenses?', 'type' => 'boolean',
                    'help' => 'Off: claims are capped at the limit.'],
                // HROne setup parity EX-F (Travel).
                ['key' => 'expense.report.multiple_travel', 'group' => 'Travel', 'label' => 'Do you want to allow multiple travel requests in an expense report?', 'type' => 'boolean',
                    'help' => 'No: a report holds one trip at most.'],
                ['key' => 'expense.travel.workflow.split_by', 'group' => 'Travel', 'label' => 'Travel request approval', 'type' => 'select',
                    'options' => ['none' => 'No, all expense categories / expense groups have the same workflow', 'category' => 'By expense category', 'group' => 'By expense group'],
                    'help' => ''],
                ['key' => 'expense.travel.workflow.split_scope', 'group' => 'Travel', 'label' => 'Which travel categories or groups have their own workflow', 'type' => 'select',
                    'options' => ['all' => 'Yes, every category (group) has its own workflow', 'listed' => 'Only the categories (groups) listed below']],
                ['key' => 'expense.travel.workflow.exclusive_categories', 'group' => 'Travel', 'label' => 'Travel categories with an exclusive workflow', 'type' => 'multiselect', 'options_from' => 'expense_categories'],
                ['key' => 'expense.travel.workflow.exclusive_groups', 'group' => 'Travel', 'label' => 'Expense groups with an exclusive travel workflow', 'type' => 'multiselect', 'options_from' => 'expense_groups'],
                ['key' => 'expense.travel.mixed_categories', 'group' => 'Travel', 'label' => 'Allow travel categories of several workflow groups in one travel request?', 'type' => 'boolean',
                    'help' => 'Yes: every group must approve its own legs.'],
                ['key' => 'expense.travel.backdated_days', 'group' => 'Travel', 'label' => 'Backdated travel requests allowed up to (days; 0 = not allowed)', 'type' => 'number', 'min' => 0, 'max' => 365],
                ['key' => 'expense.travel.backdated_reason_required', 'group' => 'Travel', 'label' => 'Ask for the delay reason on a backdated travel request?', 'type' => 'boolean'],
                ['key' => 'expense.travel.multi_leg', 'group' => 'Travel', 'label' => 'Allow multi-leg or multiple travel in one request?', 'type' => 'boolean',
                    'help' => ''],
                ['key' => 'expense.travel.advance_allowed', 'group' => 'Travel', 'label' => 'Allow an expense advance inside the travel request?', 'type' => 'boolean',
                    'help' => 'The advance is approved or rejected with the trip.'],
                ['key' => 'expense.travel.block_overlap', 'group' => 'Travel', 'label' => 'Restrict overlapping travel requests?', 'type' => 'boolean'],
                ['key' => 'expense.travel.same_day_turnaround', 'group' => 'Travel', 'label' => 'Allow a trip to start on the day another ends?', 'type' => 'boolean'],
                ['key' => 'expense.travel.on_attendance_calendar', 'group' => 'Travel', 'label' => 'Show approved travel on the attendance calendar?', 'type' => 'boolean',
                    'help' => 'Attendance still comes from on-duty requests.'],
            ],
            'policy_types' => ['expense', 'expense_advance'],
            'links' => [
                ['label' => 'Expense categories', 'target' => 'App\\Filament\\Resources\\ExpenseCategories\\ExpenseCategoryResource'],
                ['label' => 'Expense groups', 'target' => 'App\\Filament\\Resources\\ExpenseGroups\\ExpenseGroupResource'],
                ['label' => 'Location groups', 'target' => 'App\\Filament\\Resources\\ExpenseLocationGroups\\ExpenseLocationGroupResource'],
                ['label' => 'Tax', 'target' => 'App\\Filament\\Resources\\ExpenseTaxTypes\\ExpenseTaxTypeResource'],
                ['label' => 'Currency (exchange rates)', 'target' => 'App\\Filament\\Resources\\ExchangeRates\\ExchangeRateResource'],
                ['label' => 'Expense and travel forms', 'target' => 'App\\Filament\\Pages\\ExpenseFormSetup'],
                ['label' => 'Expense and travel form fields (custom fields)', 'target' => 'App\\Filament\\Resources\\CustomFields\\CustomFieldResource'],
                ['label' => 'Expense receipts', 'target' => 'App\\Filament\\Resources\\ExpenseReceipts\\ExpenseReceiptResource'],
                ['label' => 'Expense reports', 'target' => 'App\\Filament\\Resources\\ExpenseReports\\ExpenseReportResource'],
                ['label' => 'Expense advances', 'target' => 'App\\Filament\\Resources\\ExpenseAdvances\\ExpenseAdvanceResource'],
                ['label' => 'Travel requests (and travel desk bookings)', 'target' => 'App\\Filament\\Resources\\TravelRequests\\TravelRequestResource'],
                ['label' => 'Pay expenses', 'target' => 'App\\Filament\\Pages\\PayExpenses'],
                ['label' => 'Dispense advances', 'target' => 'App\\Filament\\Pages\\DispenseAdvances'],
                ['label' => 'Advance recovery', 'target' => 'App\\Filament\\Pages\\AdvanceRecovery'],
                ['label' => 'Expense reports (report library: Expense & travel)', 'target' => 'App\\Filament\\Pages\\ReportLibraryPage'],
                ['label' => 'Expense dashboard (Dashboards → Add the expense dashboard)', 'target' => 'App\\Filament\\Resources\\Dashboards\\DashboardResource'],
                ['label' => 'Expense cover letter templates', 'target' => 'App\\Filament\\Resources\\LetterTemplates\\LetterTemplateResource'],
            ],
        ],

        'performance' => [
            'label' => 'Performance',
            'description' => '',
            'icon' => 'heroicon-o-arrow-trending-up',
            'settings' => [
                // HP-8b: performance cycle, rating publication and goal editing.
                ['key' => 'performance.cycle.default_type', 'label' => 'Performance cycle (default type of a new cycle)', 'type' => 'select', 'options' => ['annual' => 'Annual', 'half_yearly' => 'Half-yearly', 'quarterly' => 'Quarterly', 'probation' => 'Probation', 'project' => 'Project']],
                ['key' => 'performance.year_start_month', 'label' => 'Cycle starting month', 'type' => 'select', 'options' => [0 => 'Not set (cycle dates typed by hand)', 1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'], 'help' => ''],
                ['key' => 'performance.rating_publish', 'label' => 'How do you want to publish performance rating?', 'type' => 'select', 'options' => ['auto' => 'Auto (when the appraisal is finalized)', 'manual' => 'Manual (HR publishes the ratings)'], 'help' => 'Manual: employees see ratings only after "Publish ratings".'],
                ['key' => 'performance.goals.edit_only_in_goal_stage', 'label' => 'Goal edit allowed only during goal period', 'type' => 'boolean', 'help' => ''],
                ['key' => 'performance.rating.final_decimals', 'label' => 'Final rating in decimals', 'type' => 'select', 'options' => [0 => 'No (a scale level)', 1 => 'One decimal', 2 => 'Two decimals']],
                ['key' => 'performance.rating.rounding', 'label' => 'Round off the rating (default rating and label)', 'type' => 'select', 'options' => ['round' => 'To the nearest', 'floor' => 'Down', 'ceil' => 'Up']],
                ['key' => 'performance.profile.show_360', 'label' => '360 degree feedback will be visible on employee profile', 'type' => 'boolean', 'help' => 'Shown after the rating is published, anonymous authors hidden.'],
                // HP-8b: one-on-ones.
                ['key' => 'performance.one_on_one.scope', 'label' => 'Who can the initiator schedule a 1-on-1 with?', 'type' => 'select', 'options' => ['team' => 'Team members', 'organisation' => 'Anyone in the organisation']],
                ['key' => 'performance.one_on_one.feedback_from', 'label' => 'Roles who receive a feedback card after a 1-on-1', 'type' => 'multiselect', 'options' => ['initiator' => 'Initiator of the 1-on-1', 'participant' => 'Participant in the 1-on-1']],
                // HP-8b: scheduled goal check-in prompts.
                ['key' => 'performance.checkin.company.interval', 'label' => 'Goal check-in: company (creators of company and business goals)', 'type' => 'select', 'options' => ['none' => 'None', 'weekly' => 'Weekly', 'monthly' => 'Monthly']],
                ['key' => 'performance.checkin.company.day', 'label' => 'Company check-in day (weekly: 1 = Monday … 7 = Sunday; monthly: day 1–28)', 'type' => 'number', 'min' => 1, 'max' => 28],
                ['key' => 'performance.checkin.team.interval', 'label' => 'Goal check-in: team (creators of department and team goals)', 'type' => 'select', 'options' => ['none' => 'None', 'weekly' => 'Weekly', 'monthly' => 'Monthly']],
                ['key' => 'performance.checkin.team.day', 'label' => 'Team check-in day (weekly: 1 = Monday … 7 = Sunday; monthly: day 1–28)', 'type' => 'number', 'min' => 1, 'max' => 28],
                ['key' => 'performance.checkin.employee.interval', 'label' => 'Goal check-in: employee (employees with active goals)', 'type' => 'select', 'options' => ['none' => 'None', 'weekly' => 'Weekly', 'monthly' => 'Monthly']],
                ['key' => 'performance.checkin.employee.day', 'label' => 'Employee check-in day (weekly: 1 = Monday … 7 = Sunday; monthly: day 1–28)', 'type' => 'number', 'min' => 1, 'max' => 28],
                ['key' => 'performance.checkin.send_at', 'label' => 'Scheduled time (hour of the day, organisation clock)', 'type' => 'number', 'min' => 0, 'max' => 23],
                // HP-8a: goals and units of measurement.
                ['key' => 'performance.goals.kpi_due_date', 'label' => 'Add a due date to each KPI (key result)', 'type' => 'boolean'],
                ['key' => 'performance.units.employee_can_add', 'label' => 'Employees can add their own units of measurement', 'type' => 'boolean', 'help' => ''],
                // HP-8c: KPI rating formulas and reverse KPIs.
                ['key' => 'performance.review.show_formula_rating', 'label' => 'Do you want to show custom (KPI formula) rating?', 'type' => 'boolean', 'help' => ''],
                ['key' => 'performance.review.formula_rating_mode', 'label' => 'How the formula rating is used in reviews', 'type' => 'select', 'options' => ['suggest' => 'Shown as a suggestion', 'prefill' => 'Filled in (reviewers may change it)', 'lock' => 'Fixed (reviewers cannot change it)']],
                ['key' => 'performance.review.show_reverse_rating', 'label' => 'Do you want to show reverse rating?', 'type' => 'boolean', 'help' => 'For goals where lower is better.'],
                // HP-8d: copy the previous review level's inputs (a goal sheet policy may decide it per employee group).
                ['key' => 'performance.review.copy_previous_level', 'label' => 'Copy last level review inputs (ratings, achievement, comments) to the next level', 'type' => 'boolean', 'help' => ''],
                // GO-1 (owner decision PER-1 / D-GO1, off until decided): HR reopens a submitted review (Review requests, appraisal Reviews tab).
                ['key' => 'performance.review.hr_reopen', 'label' => 'HR may reopen a submitted review (review reinitiate)', 'type' => 'boolean', 'help' => 'Sent back to the reviewer with a reason, until finalized.'],
                // GO-3 (owner decision PER-2 / D-GO2, off until decided): managers normalise their own reports' ratings (Team distribution).
                ['key' => 'performance.normalise.by_managers', 'label' => 'Managers may normalise their own team\'s performance ratings', 'type' => 'boolean', 'help' => 'Never their own rating, and never a finalized appraisal.'],
                // GO-4 (owner decision PER-6 / D-GO7, off until decided): actual achievement overriding the system-calculated one.
                ['key' => 'performance.goals.achievement_override', 'label' => 'Managers and HR may override the achievement the system calculates for a goal', 'type' => 'boolean', 'help' => 'Never on their own goal, and overrides count only while on.'],
                // HP-8g: bell curve (distribution targets on the calibration board) and the 9-box.
                ['key' => 'performance.distribution.check', 'label' => 'Check the rating distribution against the bell curve targets', 'type' => 'select', 'options' => ['off' => 'Off (no check)', 'warn' => 'Warn (show the gap; the cycle still closes)', 'block' => 'Block closing a cycle outside the tolerance'], 'help' => ''],
                ['key' => 'performance.distribution.tolerance_pct', 'label' => 'Tolerance (percentage points a level may differ from its target)', 'type' => 'number', 'min' => 0, 'max' => 100],
                ['key' => 'performance.nine_box.potential_source', 'label' => '9-box: potential is taken from', 'type' => 'select', 'options' => ['competencies' => 'The competency rating of the appraisal', 'talent' => 'The potential of the latest final talent assessment'], 'help' => 'Assessed potential shows only to people who may see talent data.'],
                // HP-8a: performance terminology (blank = HumIQ's own wording).
                ['key' => 'performance.labels.kra', 'label' => 'Terminology: KRA', 'type' => 'text', 'max' => 40, 'help' => ''],
                ['key' => 'performance.labels.kpi', 'label' => 'Terminology: KPI', 'type' => 'text', 'max' => 40, 'help' => ''],
                ['key' => 'performance.labels.competency', 'label' => 'Terminology: Competency', 'type' => 'text', 'max' => 40, 'help' => ''],
                ['key' => 'performance.labels.perspective', 'label' => 'Terminology: Perspective', 'type' => 'text', 'max' => 40, 'help' => ''],
                ['key' => 'performance.labels.uom', 'label' => 'Terminology: UOM', 'type' => 'text', 'max' => 40, 'help' => 'Unit of measure in which a quantity is expressed.'],
                ['key' => 'performance.labels.target', 'label' => 'Terminology: Target', 'type' => 'text', 'max' => 40, 'help' => 'The value a goal intends to reach.'],
                ['key' => 'performance.labels.feedback', 'label' => 'Terminology: Feedback', 'type' => 'text', 'max' => 40, 'help' => ''],
                ['key' => 'performance.labels.achievement', 'label' => 'Terminology: Achievement', 'type' => 'text', 'max' => 40, 'help' => 'The value reached so far against the target.'],
                ['key' => 'performance.labels.kpi_due_date', 'label' => 'Terminology: KPI due date', 'type' => 'text', 'max' => 40],
            ],
            // HP-8d / HP-8f: goal sheet and PIP policies; HP-8h / HP-8i: 360 feedback and performance policies.
            'policy_types' => ['goal_sheet', 'pip', 'feedback_360', 'performance'],
            'links' => [
                ['label' => 'Performance templates', 'target' => 'App\\Filament\\Resources\\PerformanceTemplates\\PerformanceTemplateResource'],
                ['label' => 'Goal templates', 'target' => 'App\\Filament\\Resources\\GoalTemplates\\GoalTemplateResource'],
                ['label' => 'Improvement plans', 'target' => 'App\\Filament\\Resources\\ImprovementPlans\\ImprovementPlanResource'],
                ['label' => 'Rating scales', 'target' => 'App\\Filament\\Resources\\RatingScales\\RatingScaleResource'],
                ['label' => 'KPI rating formulas', 'target' => 'App\\Filament\\Resources\\KpiRatingFormulas\\KpiRatingFormulaResource'],
                ['label' => 'Competencies', 'target' => 'App\\Filament\\Resources\\Competencies\\CompetencyResource'],
                ['label' => 'KRA library', 'target' => 'App\\Filament\\Resources\\Kras\\KraResource'],
                ['label' => 'Perspectives, initiative types and PIP reasons', 'target' => 'App\\Filament\\Resources\\PerformanceLookups\\PerformanceLookupResource'],
                ['label' => 'Units of measurement', 'target' => 'App\\Filament\\Resources\\PerformanceUnits\\PerformanceUnitResource'],
                ['label' => 'Performance cycles', 'target' => 'App\\Filament\\Resources\\PerformanceCycles\\PerformanceCycleResource'],
                // HP-8g / HP-8j: bell curve targets (on the calibration board), 9-box bands, initiatives.
                ['label' => 'Bell curve (calibration board)', 'target' => 'App\\Filament\\Pages\\CalibrationBoard'],
                ['label' => '9-box', 'target' => 'App\\Filament\\Pages\\NineBoxGrid'],
                ['label' => 'Initiatives', 'target' => 'App\\Filament\\Resources\\Initiatives\\InitiativeResource'],
                // HP-8h: 360 feedback rounds (launch, extend, close, nominations, results).
                ['label' => '360 feedback rounds', 'target' => 'App\\Filament\\Resources\\FeedbackRounds\\FeedbackRoundResource'],
            ],
        ],

        'engage' => [
            'label' => 'Engage',
            'description' => '',
            'icon' => 'heroicon-o-sparkles',
            'settings' => [
                ['key' => 'celebration.birthdays.visible_to', 'label' => "Who sees colleagues' birthdays", 'type' => 'select', 'options' => ['organisation' => 'Everyone in the organisation', 'company' => 'Their company', 'team' => 'Their team'], 'group' => 'Celebration'],
                ['key' => 'celebration.birthdays.greeting_enabled', 'label' => 'Send a birthday greeting', 'type' => 'boolean', 'group' => 'Celebration'],
                ['key' => 'celebration.birthdays.greeting_message', 'label' => 'Birthday greeting ({name}, {organisation})', 'type' => 'textarea', 'max' => 500, 'group' => 'Celebration'],
                ['key' => 'celebration.birthdays.announce_to', 'label' => 'Tell on the day', 'type' => 'select', 'options' => ['none' => 'Nobody', 'manager' => 'The manager', 'team' => 'The team'], 'group' => 'Celebration'],
                ['key' => 'celebration.birthdays.digest_enabled', 'label' => 'Send celebration managers the monthly list', 'type' => 'boolean', 'group' => 'Celebration'],
                ['key' => 'celebration.birthdays.digest_lead_days', 'label' => 'Monthly list goes out (days before the month)', 'type' => 'number', 'min' => 0, 'max' => 27, 'group' => 'Celebration'],
                ['key' => 'celebration.birthdays.notify_admins_on_day', 'label' => "Send celebration managers the day's list", 'type' => 'boolean', 'group' => 'Celebration'],
                ['key' => 'celebration.birthdays.email', 'label' => 'Also send birthday messages by email', 'type' => 'boolean', 'group' => 'Celebration'],
                // HROne setup parity HP-9a (Engage → Celebration).
                ['key' => 'celebration.birthdays.notify_roles', 'label' => "Do you want to send a message of an employee's birthday to these roles?", 'type' => 'multiselect', 'options_from' => 'roles', 'group' => 'Celebration', 'help' => "Holders get the day's list of birthdays they may see."],
                ['key' => 'celebration.work_anniversary.enabled', 'label' => 'Celebrate work anniversaries', 'type' => 'boolean', 'group' => 'Celebration', 'help' => ''],
                ['key' => 'celebration.work_anniversary.greeting_message', 'label' => 'Work anniversary greeting ({name}, {years}, {organisation})', 'type' => 'textarea', 'max' => 500, 'group' => 'Celebration'],
                ['key' => 'celebration.work_anniversary.announce_to', 'label' => 'On a work anniversary, tell', 'type' => 'select', 'options' => ['none' => 'Nobody', 'manager' => 'The manager', 'team' => 'The team'], 'group' => 'Celebration'],
                ['key' => 'celebration.work_anniversary.visible_to', 'label' => "Who sees colleagues' work anniversaries", 'type' => 'select', 'options' => ['organisation' => 'Everyone in the organisation', 'company' => 'Their company', 'team' => 'Their team'], 'group' => 'Celebration'],
                ['key' => 'celebration.work_anniversary.notify_roles', 'label' => "Do you want to send a message of an employee's work anniversary to these roles?", 'type' => 'multiselect', 'options_from' => 'roles', 'group' => 'Celebration'],
                ['key' => 'celebration.wedding_anniversary.enabled', 'label' => 'Celebrate wedding anniversaries', 'type' => 'boolean', 'group' => 'Celebration', 'help' => 'Colleagues see it only when the person shares it.'],
                ['key' => 'celebration.wedding_anniversary.greeting_message', 'label' => 'Wedding anniversary greeting ({name}, {organisation})', 'type' => 'textarea', 'max' => 500, 'group' => 'Celebration'],
                ['key' => 'celebration.wedding_anniversary.announce_to', 'label' => 'On a wedding anniversary, tell', 'type' => 'select', 'options' => ['none' => 'Nobody', 'manager' => 'The manager', 'team' => 'The team'], 'group' => 'Celebration', 'help' => 'Never for anniversaries the person keeps private.'],
                ['key' => 'celebration.wedding_anniversary.visible_to', 'label' => "Who sees colleagues' wedding anniversaries", 'type' => 'select', 'options' => ['organisation' => 'Everyone in the organisation', 'company' => 'Their company', 'team' => 'Their team'], 'group' => 'Celebration'],
                ['key' => 'celebration.wedding_anniversary.notify_roles', 'label' => "Do you want to send a message of an employee's wedding anniversary to these roles?", 'type' => 'multiselect', 'options_from' => 'roles', 'group' => 'Celebration'],
                ['key' => 'experience.welcome.enabled', 'label' => 'Do you want to show a welcome message when an employee signs in for the first time?', 'type' => 'boolean', 'group' => 'Celebration'],
                ['key' => 'experience.welcome.message', 'label' => 'Welcome message ({name}, {organisation})', 'type' => 'textarea', 'max' => 500, 'group' => 'Celebration', 'help' => ''],
                // HROne setup parity HP-9a (Engage → HR handbook).
                ['key' => 'kb.acknowledgement.due_days', 'label' => 'Due days for HR handbook acceptance', 'type' => 'number', 'min' => 0, 'max' => 365, 'group' => 'HR handbook', 'help' => '0: no due date, with reminders after 7 days.'],
                ['key' => 'kb.download_allowed', 'label' => 'Employees may download HR handbook articles', 'type' => 'boolean', 'group' => 'HR handbook', 'help' => 'Every download is audited.'],
                // HROne setup parity HP-9c (Engage → Badges, Social wall → LinkedIn and certificate).
                ['key' => 'engage.badges.per_month', 'label' => 'Badge quota: badges one person may give per month', 'type' => 'number', 'min' => 0, 'max' => 100, 'group' => 'Badges', 'help' => '0: no limit.'],
                ['key' => 'engage.badges.custom_allowed', 'label' => 'Do you want to allow custom badges?', 'type' => 'boolean', 'group' => 'Badges', 'help' => ''],
                ['key' => 'engage.badges.linkedin_share', 'label' => 'Do you want to enable share badge on LinkedIn?', 'type' => 'boolean', 'group' => 'Badges', 'help' => ''],
                ['key' => 'engage.badges.certificate_template', 'label' => 'Default certificate format (letter template)', 'type' => 'select', 'options_from' => 'certificate_templates', 'nullable' => true, 'group' => 'Badges', 'help' => ''],
                // HROne setup parity HP-9d (Engage → Reward points; Social wall → points value).
                ['key' => 'engage.points.enabled', 'label' => 'Use reward points', 'type' => 'boolean', 'group' => 'Reward points', 'help' => ''],
                ['key' => 'engage.points.value_per_point', 'label' => 'Set the monetary worth of each point', 'type' => 'number', 'min' => 0.01, 'max' => 100000, 'nullable' => true, 'group' => 'Reward points',
                    'locked_after' => ['App\\Domain\\Recognition\\Services\\RewardPoints', 'ledgerStarted'], 'help' => 'Cannot be changed once points are deposited or credited.'],
                ['key' => 'engage.points.currency', 'label' => 'Currency of the points value (ISO code, e.g. INR)', 'type' => 'text', 'max' => 3, 'pattern' => '/^[A-Z]{3}$/', 'group' => 'Reward points',
                    'locked_after' => ['App\\Domain\\Recognition\\Services\\RewardPoints', 'ledgerStarted'], 'help' => 'Locks with the points value, and payroll needs base currency.'],
                ['key' => 'engage.points.redeem_modes', 'label' => 'How may points be redeemed?', 'type' => 'multiselect', 'options' => ['payroll' => 'Through payroll (a taxable earning with the next salary)'], 'group' => 'Reward points',
                    'help' => ''],
                ['key' => 'engage.points.self_redeem', 'label' => 'May employees redeem their own points?', 'type' => 'boolean', 'group' => 'Reward points', 'help' => ''],
                // HROne setup parity HP-9e (Engage → Social wall; Celebration → show achievements).
                ['key' => 'engage.wall.enabled', 'label' => 'Use the social wall', 'type' => 'boolean', 'group' => 'Social wall', 'help' => ''],
                ['key' => 'engage.wall.scope', 'label' => 'Social wall applicability', 'type' => 'select', 'options' => ['organisation' => 'Enterprise: everyone sees the whole organisation\'s posts', 'company' => 'Company: people see the posts of their own company'], 'group' => 'Social wall',
                    'help' => 'Celebration posts keep their own visibility.'],
                ['key' => 'engage.wall.comments_disabled_for', 'label' => 'Select the posts on which you want to restrict comments', 'type' => 'multiselect', 'group' => 'Social wall',
                    'options' => ['hr_post' => 'HR post', 'badge' => 'Badges', 'skill_endorsement' => 'Skill endorsement', 'reward' => 'Rewards', 'goal_achievement' => 'Goal achievement (and other achievements)', 'new_joiner' => 'New joiner intro']],
                ['key' => 'engage.wall.festive_theme', 'label' => 'Do you want to enable the festive theme on the social wall?', 'type' => 'boolean', 'group' => 'Social wall', 'help' => ''],
                ['key' => 'engage.wall.show_achievements', 'label' => 'Do you want to show achievements on the social wall?', 'type' => 'boolean', 'group' => 'Social wall', 'help' => 'Completed goals and certificates are posted for the employee.'],
                ['key' => 'engage.wall.attachments', 'label' => 'Allow attachments on HR posts', 'type' => 'boolean', 'group' => 'Social wall'],
                // HROne setup parity HP-9f (Engage → Happiness index).
                ['key' => 'engage.mood.enabled', 'label' => 'Enable mood bot?', 'type' => 'boolean', 'group' => 'Happiness index', 'help' => 'Employees are asked for their mood on Home.'],
                ['key' => 'engage.mood.frequency', 'label' => 'Frequency of feedback', 'type' => 'select', 'options' => ['daily' => 'Daily', 'weekly' => 'Weekly', 'fortnightly' => 'Fortnightly', 'monthly' => 'Monthly'], 'group' => 'Happiness index'],
                ['key' => 'engage.mood.weekday', 'label' => 'Day of week (weekly and fortnightly)', 'type' => 'select', 'options' => [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'], 'group' => 'Happiness index',
                    'help' => ''],
                ['key' => 'engage.mood.privacy', 'label' => 'Privacy control', 'type' => 'select', 'options' => ['anonymous' => 'Anonymous: check-ins are never linked to the person', 'confidential' => 'Confidential: only a named reviewer may identify one, with a reason (audited)', 'identified' => 'Identified: HR sees who checked in'], 'group' => 'Happiness index',
                    'help' => 'Groups below the privacy threshold are never shown.'],
                // HROne parity GO-18 (Engage → Fundraisers; owner decision D-GO3).
                ['key' => 'engagement.fundraisers.payroll_deduction', 'label' => 'May fundraiser pledges be deducted from salary?', 'type' => 'boolean', 'group' => 'Fundraisers',
                    'help' => 'On: each pledge is deducted once, only with recorded consent.'],
            ],
            'policy_types' => ['reward_points'],
            'links' => [
                ['label' => 'Birthdays', 'target' => 'App\\Filament\\Pages\\Birthdays'],
                ['label' => 'Badges', 'target' => 'App\\Filament\\Resources\\Badges\\BadgeResource'],
                ['label' => 'Recognition (badges given)', 'target' => 'App\\Filament\\Resources\\Recognitions\\RecognitionResource'],
                ['label' => 'Mission statement and core values', 'target' => 'App\\Filament\\Resources\\MissionStatements\\MissionStatementResource'],
                ['label' => 'Reward points', 'target' => 'App\\Filament\\Resources\\RewardPoints\\RewardPointEntryResource'],
                ['label' => 'Social wall', 'target' => 'App\\Filament\\Pages\\SocialWall'],
                ['label' => 'Mood reasons', 'target' => 'App\\Filament\\Resources\\MoodReasons\\MoodReasonResource'],
                ['label' => 'Happiness index', 'target' => 'App\\Filament\\Pages\\HappinessIndex'],
                ['label' => 'Fundraisers', 'target' => 'App\\Filament\\Resources\\FundraiserCampaigns\\FundraiserCampaignResource'],
                ['label' => 'Announcements', 'target' => 'App\\Filament\\Resources\\Announcements\\AnnouncementResource'],
                ['label' => 'Audiences', 'target' => 'App\\Filament\\Resources\\Audiences\\AudienceResource'],
                ['label' => 'Surveys', 'target' => 'App\\Filament\\Resources\\Surveys\\SurveyResource'],
                ['label' => 'HR handbook and articles', 'target' => 'App\\Filament\\Resources\\Articles\\ArticleResource'],
                ['label' => 'Engagement campaigns', 'target' => 'App\\Filament\\Resources\\EngagementCampaigns\\EngagementCampaignResource'],
            ],
        ],

        'asset' => [
            'label' => 'Asset',
            'description' => '',
            'icon' => 'heroicon-o-computer-desktop',
            'settings' => [
                ['key' => 'asset.exit.recovery_required', 'label' => 'Relieving: assets still with the employee must be recovered (an amount in full and final settlement)', 'type' => 'boolean', 'help' => 'Off: assets may be cleared with a written reason, no deduction.'],
                ['key' => 'asset.exit.recovery_basis', 'label' => 'Amount suggested for unreturned assets', 'type' => 'select', 'options' => ['manual' => 'Entered by hand', 'book_value' => 'Book value (cost depreciated over the product or type life)']],
                ['key' => 'asset.acknowledgement.reminder_days', 'label' => 'Remind employees to acknowledge assets every (days; 0 = never)', 'type' => 'number', 'min' => 0, 'max' => 90, 'help' => 'Only for sub types that need an acknowledgement.'],
                // HROne setup parity AS-B (asset requests).
                ['key' => 'asset.onboarding.due_days', 'label' => 'New joiners: hand over their entitled assets within (days after joining)', 'type' => 'number', 'min' => 0, 'max' => 90,
                    'help' => 'Requests go to the asset type\'s owner role.'],
                ['key' => 'asset.exit.return_requests', 'label' => 'Relieving: raise a return request for every asset with a leaving employee', 'type' => 'boolean',
                    'help' => 'Requests go to the asset type\'s owner role.'],
                ['key' => 'asset.exit.return_excluded_exit_types', 'label' => 'Relieving: no return requests for these exit types', 'type' => 'multiselect', 'options_from' => 'exit_types',
                    'help' => ''],
                ['key' => 'asset.exit.return_excluded_categories', 'label' => 'Relieving: no return requests for these asset types', 'type' => 'multiselect', 'options_from' => 'asset_categories',
                    'help' => ''],
                ['key' => 'asset.exit.due_days', 'label' => 'Relieving: collect assets this many days before the last working day', 'type' => 'number', 'min' => 0, 'max' => 90],
                ['key' => 'asset.request.workflow_for', 'label' => 'Which asset requests follow a workflow (approval)?', 'type' => 'select',
                    'options' => ['none' => 'None: the owner role decides them', 'new' => 'New (and replacement)', 'return' => 'Return', 'both' => 'Both'],
                    'help' => ''],
                ['key' => 'asset.request.subtype_visible_to', 'label' => 'Asset sub type can be chosen in requests by', 'type' => 'multiselect', 'options' => ['employee' => 'Employees', 'manager' => 'Managers', 'hr' => 'HRs']],
                ['key' => 'asset.request.model_visible_to', 'label' => 'Product can be chosen in requests by', 'type' => 'multiselect', 'options' => ['employee' => 'Employees', 'manager' => 'Managers', 'hr' => 'HRs']],
            ],
            'policy_types' => ['asset'],
            'links' => [
                ['label' => 'Asset types (categories)', 'target' => 'App\\Filament\\Resources\\AssetCategories\\AssetCategoryResource'],
                ['label' => 'Asset sub types', 'target' => 'App\\Filament\\Resources\\AssetSubtypes\\AssetSubtypeResource'],
                ['label' => 'Products (asset models)', 'target' => 'App\\Filament\\Resources\\AssetModels\\AssetModelResource'],
                ['label' => 'Inventory form (custom fields)', 'target' => 'App\\Filament\\Resources\\CustomFields\\CustomFieldResource'],
                ['label' => 'Asset requests', 'target' => 'App\\Filament\\Resources\\AssetRequests\\AssetRequestResource'],
            ],
        ],

        'helpdesk' => [
            'label' => 'Helpdesk',
            'description' => '',
            'icon' => 'heroicon-o-lifebuoy',
            'settings' => [
                ['key' => 'servicedesk.show_sla_to_employee', 'label' => 'Show the SLA status to the employee who raised the request', 'type' => 'boolean', 'help' => 'Employees never see who works on it.'],
                ['key' => 'servicedesk.feedback_required', 'label' => 'Feedback is mandatory when the employee closes a resolved request', 'type' => 'boolean', 'help' => 'Only in categories that ask for feedback.'],
            ],
            'policy_types' => ['helpdesk'],
            'links' => [
                ['label' => 'Ticket categories', 'target' => 'App\\Filament\\Resources\\TicketCategories\\TicketCategoryResource'],
                ['label' => 'Resolver rules', 'target' => 'App\\Filament\\Resources\\ServiceResolverRules\\ServiceResolverRuleResource'],
                ['label' => 'Service catalogue', 'target' => 'App\\Filament\\Resources\\ServiceDefinitions\\ServiceDefinitionResource'],
                ['label' => 'SLA policies', 'target' => 'App\\Filament\\Resources\\ServiceSlaPolicies\\ServiceSlaPolicyResource'],
                ['label' => 'Grievance categories', 'target' => 'App\\Filament\\Resources\\GrievanceCategories\\GrievanceCategoryResource'],
            ],
        ],

        'learning' => [
            'label' => 'Learning',
            'description' => 'Courses, paths, programmes, providers and instructors.',
            'icon' => 'heroicon-o-academic-cap',
            'settings' => [],
            'policy_types' => [],
            'links' => [
                ['label' => 'Courses', 'target' => 'App\\Filament\\Resources\\Courses\\CourseResource'],
                ['label' => 'Learning paths', 'target' => 'App\\Filament\\Resources\\LearningPaths\\LearningPathResource'],
                ['label' => 'Learning programmes', 'target' => 'App\\Filament\\Resources\\LearningPrograms\\LearningProgramResource'],
                ['label' => 'Providers', 'target' => 'App\\Filament\\Resources\\LearningProviders\\LearningProviderResource'],
                ['label' => 'Instructors', 'target' => 'App\\Filament\\Resources\\LearningInstructors\\LearningInstructorResource'],
            ],
        ],

        'automation' => [
            'label' => 'Automation',
            'description' => '',
            'icon' => 'heroicon-o-bolt',
            'settings' => [
                ['key' => 'configuration.approval.minimum_risk', 'label' => 'Configuration changes needing approval start at risk', 'type' => 'select', 'options' => ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High']],
                ['key' => 'workflow.manager_reliever_user_id', 'label' => 'Reliever for the line manager (approvals when the manager\'s account is inactive or there is no manager)', 'type' => 'select', 'options_from' => 'users', 'help' => 'A workflow step\'s own fallback approver comes first.'],
                // HROne setup parity P3 (Inbox → Inbox actions): the actions each request type offers in the Approval Center.
                ['key' => 'inbox.bulk_approval.types', 'label' => 'Bulk approval: request types approvers may approve several at once', 'type' => 'multiselect', 'options_from' => 'approval_kinds', 'group' => 'Inbox actions', 'help' => ''],
                ['key' => 'inbox.discussion.types', 'label' => 'Discussion: request types with a conversation between the requester and the approvers', 'type' => 'multiselect', 'options_from' => 'approval_kinds', 'group' => 'Inbox actions', 'help' => 'Read by requester, approvers and people who see every task.'],
                ['key' => 'inbox.send_back.types', 'label' => 'Send back: request types an approver may return to the requester for changes', 'type' => 'multiselect', 'options_from' => 'approval_kinds', 'group' => 'Inbox actions', 'help' => ''],
                // HROne setup parity P4 (Inbox → Delegate, Move to archive).
                ['key' => 'inbox.delegation.types', 'label' => 'Delegate: request types an out-of-office delegate may decide in the approver\'s place', 'type' => 'multiselect', 'options_from' => 'approval_kinds', 'group' => 'Inbox actions', 'help' => ''],
                ['key' => 'inbox.archive.types', 'label' => 'Move to archive: request types an approver may archive from their queue', 'type' => 'multiselect', 'options_from' => 'approval_kinds', 'group' => 'Inbox actions', 'help' => 'Archiving only hides it, and reminders still run.'],
                // HROne setup parity P4 (Inbox → Archive inbox).
                ['key' => 'inbox.archive.enabled', 'label' => 'Do you want to enable bulk archiving?', 'type' => 'boolean', 'group' => 'Archive inbox'],
                ['key' => 'inbox.archive.mode', 'label' => 'How do you want to archive the tasks?', 'type' => 'select', 'options' => ['manual' => 'Manual (each person archives what is waiting too long)', 'auto' => 'Automatic (every night)'], 'group' => 'Archive inbox'],
                ['key' => 'inbox.archive.after_days', 'label' => 'After how many days do you want to archive tasks?', 'type' => 'number', 'min' => 1, 'max' => 365, 'group' => 'Archive inbox', 'help' => 'Counted from the day the request was raised.'],
                ['key' => 'inbox.archive.excluded_types', 'label' => 'Do you want to exclude any tasks? (never archived in bulk)', 'type' => 'multiselect', 'options_from' => 'approval_kinds', 'group' => 'Archive inbox'],
                // HROne setup parity P4 (Inbox → Employee request lock).
                ['key' => 'inbox.ess_lock.enabled', 'label' => 'Do you want to enable ESS lock for employees?', 'type' => 'boolean', 'group' => 'Employee request lock', 'help' => 'Locks employees\' own requests while tasks are overdue.'],
                ['key' => 'inbox.ess_lock.basis', 'label' => 'When are requests locked?', 'type' => 'select', 'options' => ['overdue_tasks' => 'While the employee has overdue tasks', 'period' => 'During the lock period below', 'both' => 'Both'], 'group' => 'Employee request lock'],
                ['key' => 'inbox.ess_lock.after_days', 'label' => 'Lock period: tasks overdue by more than (days)', 'type' => 'number', 'min' => 1, 'max' => 90, 'group' => 'Employee request lock', 'help' => ''],
                ['key' => 'inbox.ess_lock.task_kinds', 'label' => 'Tasks that count (blank = every kind)', 'type' => 'multiselect', 'options_from' => 'employee_task_kinds', 'group' => 'Employee request lock'],
                ['key' => 'inbox.ess_lock.period_from', 'label' => 'Lock requests from (date, blank = no start)', 'type' => 'date', 'group' => 'Employee request lock'],
                ['key' => 'inbox.ess_lock.period_to', 'label' => 'Lock requests until (date, blank = no end)', 'type' => 'date', 'group' => 'Employee request lock'],
                ['key' => 'inbox.ess_lock.request_kinds', 'label' => 'Requests that are locked (blank = every self-service request)', 'type' => 'multiselect', 'options_from' => 'ess_request_kinds', 'group' => 'Employee request lock'],
                ['key' => 'inbox.ess_lock.employee_ids', 'label' => 'Lock only these employees (blank = everyone)', 'type' => 'multiselect', 'options_from' => 'employees', 'searchable' => true, 'group' => 'Employee request lock'],
                ['key' => 'inbox.ess_lock.exempt_employee_ids', 'label' => 'Exempted employees', 'type' => 'multiselect', 'options_from' => 'employees', 'searchable' => true, 'group' => 'Employee request lock', 'help' => 'Search by name or employee code.'],
                // HROne setup parity P5 (Workflow → conditional workflow).
                ['key' => 'workflow.first_match_only', 'label' => 'Start only the first matching workflow of a trigger (by priority)', 'type' => 'boolean', 'help' => 'Off: every matching workflow starts.'],
                // HROne parity RQ-2 (request chrome): following up one's own request.
                ['key' => 'requests.reminder.min_hours', 'label' => 'Send reminder: hours a requester waits between two reminders about the same request', 'type' => 'number', 'min' => 1, 'max' => 720, 'group' => 'Requests', 'help' => ''],
                ['key' => 'requests.notify_others.types', 'label' => 'Notify others: request types whose requester may inform colleagues (with a message of up to 500 characters)', 'type' => 'multiselect', 'options_from' => 'request_types', 'group' => 'Requests', 'help' => ''],
            ],
            'policy_types' => [],
            'links' => [
                ['label' => 'Roles', 'target' => 'App\\Filament\\Resources\\Roles\\RoleResource'],
                ['label' => 'Roles by person', 'target' => 'App\\Filament\\Pages\\RolesByPerson'],
                ['label' => 'Workflows', 'target' => 'App\\Filament\\Resources\\Workflows\\WorkflowResource'],
                ['label' => 'Notification rules', 'target' => 'App\\Filament\\Resources\\NotificationRules\\NotificationRuleResource'],
                ['label' => 'Notification templates', 'target' => 'App\\Filament\\Resources\\NotificationTemplates\\NotificationTemplateResource'],
                ['label' => 'All policies', 'target' => 'App\\Filament\\Resources\\Policies\\PolicyResource'],
                ['label' => 'Configuration changes', 'target' => 'App\\Filament\\Resources\\ConfigurationChanges\\ConfigurationChangeResource'],
                ['label' => 'Clone history (configuration copied within or across companies)', 'target' => 'App\\Filament\\Resources\\ConfigurationCloneOperations\\ConfigurationCloneOperationResource'],
                ['label' => 'Approvals (Approval Center)', 'target' => 'App\\Filament\\Pages\\Approvals'],
                ['label' => 'Task inbox (incl. requests sent back to you)', 'target' => 'App\\Filament\\Pages\\TaskInbox'],
                ['label' => 'Out of office (delegations)', 'target' => 'App\\Filament\\Pages\\OutOfOffice'],
            ],
        ],

        'governance' => [
            'label' => 'Governance',
            'description' => 'Security, data retention, data export and the audit trail.',
            'icon' => 'heroicon-o-shield-check',
            'settings' => [
                ['key' => 'security.mfa_required', 'label' => 'Require two-factor sign-in', 'type' => 'boolean'],
                ['key' => 'security.password_min_length', 'label' => 'Minimum password length', 'type' => 'number', 'min' => 8, 'max' => 64],
                ['key' => 'security.password_expiry_days', 'label' => 'Passwords expire after (days, 0 = never)', 'type' => 'number', 'min' => 0, 'max' => 365, 'help' => 'Changed at the next sign-in, not for single sign-on.'],
                ['key' => 'security.password_expiry_warning_days', 'label' => 'Remind before a password expires (days, 0 = no reminder)', 'type' => 'number', 'min' => 0, 'max' => 60],
                ['key' => 'security.password_require_symbol', 'label' => 'Strict password: also require a symbol', 'type' => 'boolean', 'help' => 'On top of length, upper and lower case, and a number.'],
                ['key' => 'security.password_block_personal', 'label' => 'Strict password: refuse the person\'s name, e-mail or employee code in it', 'type' => 'boolean'],
                ['key' => 'security.password_history_count', 'label' => 'Restrict recently used passwords: how many (0 = no restriction)', 'type' => 'number', 'min' => 0, 'max' => 24],
                ['key' => 'security.disable_login_states', 'label' => 'Disable login for employees in these statuses', 'type' => 'multiselect', 'options_from' => 'login_disable_states', 'help' => 'Sign-in comes back when they leave the status.'],
                ['key' => 'security.session_idle_minutes', 'label' => 'Sign out after inactivity (minutes, 0 = never)', 'type' => 'number', 'min' => 0, 'max' => 1440],
                ['key' => 'security.ip_allowlist', 'label' => 'Allowed IP addresses (comma separated, blank = any)', 'type' => 'textarea', 'max' => 2000],
                ['key' => 'retention.ai_interactions_days', 'label' => 'Keep assistant conversations (days)', 'type' => 'number', 'min' => 1, 'max' => 3650],
                ['key' => 'retention.notification_deliveries_days', 'label' => 'Keep notification deliveries (days)', 'type' => 'number', 'min' => 1, 'max' => 3650],
                ['key' => 'retention.report_runs_days', 'label' => 'Keep report runs (days)', 'type' => 'number', 'min' => 1, 'max' => 3650],
                // HROne parity CA-11: the API call log.
                ['key' => 'retention.api_request_logs_days', 'label' => 'Keep API call logs (days)', 'type' => 'number', 'min' => 1, 'max' => 3650],
                ['key' => 'ai.external_data_policy', 'label' => 'Data the assistant may send to an external AI provider', 'type' => 'select', 'options' => ['none' => 'None', 'allowed' => 'Allowed data', 'restricted' => 'Restricted data too']],
                ['key' => 'warehouse.export_enabled', 'label' => 'Daily data-warehouse feed', 'type' => 'boolean'],
                ['key' => 'warehouse.include_sensitive', 'label' => 'Include sensitive fields in the warehouse feed', 'type' => 'boolean'],
                ['key' => 'warehouse.retention_days', 'label' => 'Keep warehouse snapshots (days)', 'type' => 'number', 'min' => 1, 'max' => 3650],
                // HROne setup parity P2 (Data import → Import approval).
                ['key' => 'imports.approval_mode', 'label' => 'Who approves an upload (do you want workflows on import?)', 'type' => 'select', 'options' => ['self' => 'The person working on it (as before)', 'other_person' => 'Another person (maker-checker)', 'workflow' => 'A workflow'], 'group' => 'Data import', 'help' => 'While no workflow runs, another person approves.'],
                ['key' => 'imports.approval_types', 'label' => 'Upload types this applies to (blank = every type)', 'type' => 'multiselect', 'options_from' => 'import_types', 'group' => 'Data import'],
                ['key' => 'imports.approver_role', 'label' => 'Only holders of this role approve uploads (blank = anyone allowed for that upload type)', 'type' => 'roles', 'nullable' => true, 'group' => 'Data import'],
                ['key' => 'imports.undo_hours', 'label' => 'Undo allowed for (hours after import; 0 = no undo)', 'type' => 'number', 'min' => 0, 'max' => 720, 'group' => 'Data import'],
            ],
            'policy_types' => [],
            'links' => [
                ['label' => 'Security policy', 'target' => 'App\\Filament\\Pages\\SecurityPolicyPage'],
                ['label' => 'Data export', 'target' => 'App\\Filament\\Pages\\DataExportPage'],
                ['label' => 'Audit trail', 'target' => 'App\\Filament\\Resources\\AuditEvents\\AuditEventResource'],
                ['label' => 'Recent uploads (every module, last twelve months)', 'target' => 'App\\Filament\\Pages\\RecentUploads'],
                ['label' => 'Users', 'target' => 'App\\Filament\\Resources\\Users\\UserResource'],
            ],
        ],

        // HROne setup parity CA-1 (Access rights): roles and what they grant, who holds them, and each user's organisation
        // scope (data access). CA-9 / SV-7: module data-access groups, role membership rules (on each role), page access per
        // My space item (on each role), widget, calendar and geo access.
        'access' => [
            'label' => 'Access rights',
            'description' => '',
            'icon' => 'heroicon-o-key',
            'settings' => [
                ['key' => 'home.hidden_blocks', 'label' => 'Home cards switched off for everyone', 'type' => 'multiselect', 'options_from' => 'home_blocks', 'group' => 'Widget access', 'help' => ''],
                ['key' => 'home.block_order', 'label' => 'Cards to show first, in this order (card keys, comma separated)', 'type' => 'text', 'max' => 500, 'pattern' => '/^[a-z_]+(\s*,\s*[a-z_]+)*$/', 'group' => 'Widget access', 'help' => 'Keys: personal, decisions, attention, day, requests, changes, team, foryou, operations, payroll, workforce, governance, intelligence, mood, team_pulse, birthdays, wall_of_fame, wall, mission, circle, momentum, actions.'],
                ['key' => 'calendar.manager_events', 'label' => 'Team calendar: events managers see for their team', 'type' => 'multiselect', 'options_from' => 'calendar_events', 'group' => 'Calendar access', 'help' => 'Managers see events only of records they may open.'],
                ['key' => 'calendar.hr_events', 'label' => 'Team calendar: events HR sees for their access scope', 'type' => 'multiselect', 'options_from' => 'calendar_events', 'group' => 'Calendar access'],
                ['key' => 'geo_dashboard.checkins_visible_to', 'label' => 'Geo dashboard: who sees today\'s check-ins with a location', 'type' => 'multiselect', 'options_from' => 'geo_audiences', 'group' => 'Geo access', 'help' => 'None: nobody sees check-in locations, and openings are audited.'],
                ['key' => 'geo_dashboard.headcount_visible_to', 'label' => 'Geo dashboard: who sees the headcount by location', 'type' => 'multiselect', 'options_from' => 'geo_audiences', 'group' => 'Geo access'],
                // HROne parity CA-10 (CXO access): views are made in Analytics → Dashboard builder ("Add a CXO view").
                ['key' => 'analytics.views.email', 'label' => 'Shared dashboard views: also send their notices by e-mail', 'type' => 'boolean', 'group' => 'CXO access', 'help' => 'E-mails carry the view\'s link, never figures.'],
            ],
            'policy_types' => [],
            'links' => [
                ['label' => 'Roles (page and action access)', 'target' => 'App\\Filament\\Resources\\Roles\\RoleResource'],
                ['label' => 'Roles by person', 'target' => 'App\\Filament\\Pages\\RolesByPerson'],
                ['label' => 'Users and their data access', 'target' => 'App\\Filament\\Resources\\Users\\UserResource'],
                ['label' => 'Data access groups (by module)', 'target' => 'App\\Filament\\Resources\\AccessScopeGroups\\AccessScopeGroupResource'],
                ['label' => 'Team calendar', 'target' => 'App\\Filament\\Pages\\TeamCalendar'],
                ['label' => 'Geo dashboard', 'target' => 'App\\Filament\\Pages\\GeoDashboard'],
                ['label' => 'CXO views (dashboard builder)', 'target' => 'App\\Filament\\Resources\\Dashboards\\DashboardResource'],
                ['label' => 'Security policy', 'target' => 'App\\Filament\\Pages\\SecurityPolicyPage'],
            ],
        ],

        'integration' => [
            'label' => 'Integration',
            'description' => 'API keys, webhooks, single sign-on and external systems.',
            'icon' => 'heroicon-o-link',
            'settings' => [],
            'policy_types' => [],
            'links' => [
                ['label' => 'API keys', 'target' => 'App\\Filament\\Resources\\ApiKeys\\ApiKeyResource'],
                ['label' => 'Webhooks', 'target' => 'App\\Filament\\Resources\\WebhookEndpoints\\WebhookEndpointResource'],
                ['label' => 'Single sign-on', 'target' => 'App\\Filament\\Resources\\SsoConnections\\SsoConnectionResource'],
                ['label' => 'External systems', 'target' => 'App\\Filament\\Resources\\IntegrationSystems\\IntegrationSystemResource'],
                ['label' => 'Exchange rates', 'target' => 'App\\Filament\\Resources\\ExchangeRates\\ExchangeRateResource'],
            ],
        ],

        'analytics' => [
            'label' => 'Analytics',
            'description' => 'Reports, the report library and dashboards.',
            'icon' => 'heroicon-o-chart-bar',
            'settings' => [],
            'policy_types' => [],
            'links' => [
                ['label' => 'Report library', 'target' => 'App\\Filament\\Pages\\ReportLibraryPage'],
                ['label' => 'Reports', 'target' => 'App\\Filament\\Resources\\Reports\\ReportResource'],
                ['label' => 'Dashboards', 'target' => 'App\\Filament\\Resources\\Dashboards\\DashboardResource'],
            ],
        ],
    ],
];
