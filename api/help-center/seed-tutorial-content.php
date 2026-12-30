<?php
/**
 * EN: Handles API endpoint/business logic in `api/help-center/seed-tutorial-content.php`.
 * AR: يدير منطق واجهات API والعمليات الخلفية في `api/help-center/seed-tutorial-content.php`.
 */
/**
 * Help Center - Detailed tutorial content explaining the entire RATEB.
 * Used by seedDefaultTutorials() to populate training material.
 * Returns array: category_id => [title, overview, content_html]
 */

if (!function_exists('help_center_seed_content')) {

function help_center_seed_content() {
    return [
        1 => [
            'Getting Started – Complete Program Overview',
            'Introduction to the RATEB: login, navigation, and how each section fits together.',
            '<h2>What is the RATEB?</h2>
            <p>The RATEB is a full business management system. After you log in, you use the left sidebar to open <strong>Dashboard</strong>, <strong>Agent</strong>, <strong>SubAgent</strong>, <strong>Workers</strong>, <strong>Cases</strong>, <strong>Accounting</strong>, <strong>HR</strong>, <strong>Reports</strong>, <strong>Contact</strong>, <strong>Notifications</strong>, and <strong>System Settings</strong>. Each section has its own screen and purpose.</p>
            <h2>Logging In and First Steps</h2>
            <p>Go to the login page, enter your username and password, and click to sign in. If you forget your password, use the "Forgot password" link. After login you are taken to the <strong>Dashboard</strong>.</p>
            <h2>Understanding the Navigation</h2>
            <p>The main navigation is on the left. Only menu items you have permission to see will appear. Click any item (e.g. Agent, Workers, Accounting) to open that section. At the bottom of the menu you will find <strong>Help &amp; Learning Center</strong> (this guide) and <strong>System Settings</strong> (for admins).</p>
            <h2>How the Sections Work Together</h2>
            <p><strong>Dashboard</strong> gives you an overview. <strong>Agent</strong> and <strong>SubAgent</strong> manage your agents and sub-agents. <strong>Workers</strong> holds worker profiles and documents. <strong>Cases</strong> tracks cases or files. <strong>Accounting</strong> handles money, accounts, and transactions. <strong>HR</strong> covers employees and HR settings. <strong>Reports</strong> lets you run and view reports. <strong>Contact</strong> is for contact management. <strong>Notifications</strong> shows system alerts. Use this Help Center to learn each section in detail.</p>
            <h2>Expert Tips</h2>
            <ul><li>Bookmark the Dashboard or main page for quick access.</li><li>Check Notifications regularly so you do not miss important alerts.</li><li>Use the Help &amp; Learning Center whenever you need step-by-step guidance.</li></ul>'
        ],
        2 => [
            'Dashboard – Full Explanation',
            'What the Dashboard shows, how to read it, and how to use it for daily oversight.',
            '<h2>Purpose of the Dashboard</h2>
            <p>The Dashboard is your home screen after login. It shows a high-level overview of the program: key numbers, recent activity, and shortcuts so you can monitor the business without opening every section.</p>
            <h2>What You See on the Dashboard</h2>
            <p>Typical elements include: <strong>Summary cards or stats</strong> (e.g. total agents, workers, cases, or financial totals), <strong>Charts or graphs</strong> (e.g. trends over time), and <strong>Quick links or lists</strong> (e.g. recent items or pending tasks). The exact layout depends on your role and how the system is configured.</p>
            <h2>How to Use the Dashboard</h2>
            <ol><li>Open the program and land on the Dashboard (or click <strong>Dashboard</strong> in the left menu).</li><li>Review the summary numbers and charts to see current status and trends.</li><li>Use any filters or date ranges if the Dashboard offers them.</li><li>Click through links or buttons to go to the detailed section (e.g. Agents, Workers, Accounting) when you need to take action or see more detail.</li></ol>
            <h2>Expert Tips</h2>
            <ul><li>Refresh the page to get the latest data.</li><li>Use the Reports section for deeper analysis; the Dashboard is for a quick overview.</li><li>If you do not see certain numbers, your role may not have permission—contact your administrator.</li></ul>'
        ],
        3 => [
            'User Management & Permissions – Full Explanation',
            'How users, roles, and permissions work in the program and how to manage them (usually in System Settings).',
            '<h2>What User Management Covers</h2>
            <p>The program is used by multiple users. Each user has a <strong>role</strong> (e.g. Admin, Manager, Operator). Roles are linked to <strong>permissions</strong> that control what each user can see and do (e.g. view agents, edit workers, manage accounting). User management is typically done under <strong>System Settings</strong> or a dedicated Users/Roles area.</p>
            <h2>Main Concepts</h2>
            <p><strong>Users:</strong> People who log in (username, password, maybe name and email). <strong>Roles:</strong> Groups such as Admin or HR Manager. <strong>Permissions:</strong> Fine-grained rights like "view_agents", "edit_workers", "manage_settings". A user gets permissions through their role. Only users with the right permission can access certain menus and actions.</p>
            <h2>How to Manage Users and Permissions</h2>
            <ol><li>Go to <strong>System Settings</strong> (or the Users/Permissions section) from the left menu. You need admin or equivalent permission.</li><li>To add a user: create a new user, set username and password, and assign a role.</li><li>To change what a role can do: edit the role and enable or disable specific permissions (e.g. view reports, manage HR).</li><li>Save changes. The user will see only the menus and actions allowed by their role.</li></ol>
            <h2>Expert Tips</h2>
            <ul><li>Follow the principle of least privilege: give each role only the permissions it needs.</li><li>Review roles when job duties change.</li><li>Keep admin accounts secure and limit how many users have full access.</li></ul>'
        ],
        4 => [
            'Contracts & Recruitment – Full Explanation',
            'How contracts and recruitment are handled in the program (agents, workers, visas, or related modules).',
            '<h2>What This Section Is For</h2>
            <p>The program supports contract and recruitment workflows. This may be part of <strong>Agent</strong>, <strong>SubAgent</strong>, <strong>Workers</strong>, <strong>Cases</strong>, or a dedicated Contracts/Recruitment area. It is used to create agreements, track recruitment steps, and keep records in one place.</p>
            <h2>Main Features</h2>
            <p>You can typically: create and store contracts, link them to agents or clients, track status (draft, active, expired), manage recruitment steps (e.g. applications, visas), and view lists filtered by status or date.</p>
            <h2>How to Use Contracts and Recruitment</h2>
            <ol><li>Open the relevant section from the menu (e.g. Agent, Workers, or Contracts).</li><li>To add a contract: create a new record, fill in parties, dates, and terms; attach documents if the system allows.</li><li>To track recruitment: use the workflow or status fields to move candidates or workers through steps (e.g. applied, approved, visa issued).</li><li>Use filters and search to find contracts or recruitment items that need action.</li></ol>
            <h2>Expert Tips</h2>
            <ul><li>Use consistent templates or fields so reporting and search work well.</li><li>Update status regularly so the team always sees the current state.</li><li>Use status filters to focus on items that need follow-up.</li></ul>'
        ],
        5 => [
            'Client Management – Full Explanation',
            'How to manage clients (agents, sub-agents, or customers) in the RATEB.',
            '<h2>What Client Management Is</h2>
            <p>In the RATEB, "clients" may be your <strong>agents</strong> or <strong>sub-agents</strong> (partners who bring workers or business) or direct customers. Client management is the place where you store their details, contacts, and history so you can work with them efficiently.</p>
            <h2>Where You Manage Clients</h2>
            <p>Use the <strong>Agent</strong> and <strong>SubAgent</strong> pages from the left menu. Agent is usually the main partner; SubAgent is often a sub-partner under an agent. Each has a list view and forms to add or edit.</p>
            <h2>How to Add and Manage a Client (Agent / SubAgent)</h2>
            <ol><li>Click <strong>Agent</strong> or <strong>SubAgent</strong> in the sidebar.</li><li>Click the button to add a new agent or sub-agent (e.g. "Add Agent").</li><li>Fill in required fields: name, contact person, phone, email, address, and any IDs or codes your company uses.</li><li>Save. You can later attach workers, cases, or contracts to this agent or sub-agent.</li><li>To edit: open the record from the list and update the fields, then save.</li></ol>
            <h2>Using Client Data in the Rest of the Program</h2>
            <p>When you create workers, cases, or financial records, you often select an agent or sub-agent. That links the data to the right client so you can report and follow up by client.</p>
            <h2>Expert Tips</h2>
            <ul><li>Keep contact details and names consistent so search and reports are accurate.</li><li>Use notes or custom fields to record important agreements or calls.</li><li>Check the Reports section to see activity or revenue by agent/sub-agent.</li></ul>'
        ],
        6 => [
            'Worker Management – Full Explanation',
            'Complete guide to the Workers section: adding workers, documents, status, and daily management.',
            '<h2>What the Workers Section Does</h2>
            <p>The <strong>Workers</strong> section is where you register and manage workers (employees or labour). You store their personal data, documents (e.g. ID, visa, contract), and status (e.g. active, suspended, completed). Workers are often linked to an agent or sub-agent and to cases or contracts.</p>
            <h2>Opening the Workers Section</h2>
            <p>Click <strong>Workers</strong> in the left menu. You will see a list (table) of workers. You can search, filter by status or agent, and open each worker to view or edit.</p>
            <h2>Adding a New Worker</h2>
            <ol><li>Click the button to add a worker (e.g. "Add Worker" or "+ New").</li><li>Fill in the form: name, nationality, ID number, contact details, and any required fields (e.g. agent, visa type, start date).</li><li>Save the worker. Then go to the documents area for this worker to upload ID, visa, contract, or other files if the system supports it.</li></ol>
            <h2>Managing Documents and Status</h2>
            <p>Open a worker record. Use the documents tab or section to upload and label files. Change the worker status (e.g. active, suspended, left) when their situation changes. Some systems track Musaned or other external statuses—update those as required.</p>
            <h2>Expert Tips</h2>
            <ul><li>Upload and verify documents as soon as you have them to avoid delays.</li><li>Use filters (by status, agent, or date) to find workers who need attention.</li><li>Keep names and IDs consistent so searches and reports are reliable.</li></ul>'
        ],
        7 => [
            'Finance & Billing – Full Explanation',
            'How Accounting works in the program: accounts, transactions, and billing.',
            '<h2>What the Accounting Section Is For</h2>
            <p>The <strong>Accounting</strong> section (opened from the left menu) handles the financial side of the business: chart of accounts, income and expenses, transactions, and billing. You can track money per agent, per worker, or per project depending on how it is set up.</p>
            <h2>Main Parts of Accounting</h2>
            <p><strong>Chart of accounts:</strong> List of accounts (e.g. cash, bank, revenue, expenses). <strong>Transactions:</strong> Each movement of money is recorded (date, amount, account, description, maybe link to agent or case). <strong>Billing:</strong> Invoicing or billing may be in Accounting or in a related module; payments and balances are tracked here.</p>
            <h2>How to Record a Transaction</h2>
            <ol><li>Open <strong>Accounting</strong> from the menu.</li><li>Find the option to add a transaction (e.g. "New Transaction" or "Add Entry").</li><li>Enter date, amount, debit and credit accounts (or choose a transaction type that fills them), description, and any link to agent/case/worker if required.</li><li>Save. The balances of the accounts will update.</li></ol>
            <h2>Viewing Balances and Reports</h2>
            <p>Use the account list or trial balance to see balances. Use <strong>Reports</strong> for profit/loss, by period or by category. Export data for backup or external reporting if the system allows.</p>
            <h2>Expert Tips</h2>
            <ul><li>Reconcile bank and cash accounts regularly to avoid errors.</li><li>Use consistent descriptions and categories so reports are meaningful.</li><li>Export or back up accounting data on a schedule.</li></ul>'
        ],
        8 => [
            'Reports & Analytics – Full Explanation',
            'How to generate and use reports in the RATEB.',
            '<h2>What Reports Are For</h2>
            <p>The <strong>Reports</strong> section lets you generate reports and analytics from the data in the program: agents, workers, cases, accounting, HR, etc. You use it to monitor performance, prepare for management, and meet compliance or audit needs.</p>
            <h2>Opening Reports</h2>
            <p>Click <strong>Reports</strong> in the left menu. You may see categories (e.g. Agents, HR, Financial) or a list of report types. Your menu may show <strong>Reports</strong> and possibly <strong>Individual Reports</strong> or <strong>Financial Reports</strong> under Accounting.</p>
            <h2>How to Run a Report</h2>
            <ol><li>Choose a report type or category (e.g. agent summary, worker list, financial report).</li><li>Set filters: date range, agent, status, or other criteria offered.</li><li>Click Run or Generate. The report appears on screen (table or chart).</li><li>Use Export (e.g. Excel or PDF) if you need to share or archive.</li></ol>
            <h2>Expert Tips</h2>
            <ul><li>Use date ranges to compare periods (e.g. this month vs last month).</li><li>Save or bookmark frequently used report settings if the system allows.</li><li>If you need a report you do not see, ask your administrator—it may be a permission or configuration.</li></ul>'
        ],
        9 => [
            'Notifications & Automation – Full Explanation',
            'How notifications and automation work in the program.',
            '<h2>What Notifications Does</h2>
            <p>The program can send <strong>Notifications</strong> to users (e.g. new case, payment received, document expiring). You see them in the <strong>Notifications</strong> area (bell icon or menu item) and sometimes as on-screen alerts.</p>
            <h2>How to Use Notifications</h2>
            <ol><li>Click <strong>Notifications</strong> in the left menu (or the bell icon).</li><li>Read the list of notifications; mark as read or open the related record (e.g. a case or worker) to take action.</li><li>If there are notification settings, choose which events you want to be notified about and how (in-app, email, etc.).</li></ol>
            <h2>Automation (If Available)</h2>
            <p>Some setups allow <strong>automation</strong> (e.g. auto-status change when a document is uploaded, or reminders). This is usually configured in System Settings or by an administrator. Users then benefit from fewer manual steps.</p>
            <h2>Expert Tips</h2>
            <ul><li>Do not ignore critical notifications (e.g. overdue or expiring items).</li><li>Review notification and automation rules periodically so they stay relevant.</li></ul>'
        ],
        10 => [
            'Troubleshooting & FAQ – Full Explanation',
            'Common issues and how to resolve them when using the RATEB.',
            '<h2>Page Not Loading or Blank Screen</h2>
            <p>Try refreshing the page (F5 or Ctrl+R). Clear your browser cache and cookies for the site. Use a supported browser (e.g. Chrome, Firefox, Edge) and keep it updated. If the problem continues, try another device or network.</p>
            <h2>Cannot Log In</h2>
            <p>Check username and password (caps lock, language). Use "Forgot password" if available. If the account is locked or disabled, an administrator must enable it in System Settings or user management.</p>
            <h2>Missing Menu or Button</h2>
            <p>Menus and actions depend on <strong>permissions</strong>. If you do not see a section or button, your role may not have the right permission. Contact your administrator to have your role updated.</p>
            <h2>Data Not Saving or Error Message</h2>
            <p>Check required fields (often marked with *). Ensure dates and numbers are in the correct format. If you see an error message, read it—it often says which field or action failed. Try again; if it persists, note the message and contact support or your administrator.</p>
            <h2>Reports or Numbers Look Wrong</h2>
            <p>Check the date range and filters. Ensure data was entered correctly in the source section (e.g. Accounting, Workers). Export and check in Excel if needed. If still wrong, report to your administrator with the report name and filters used.</p>
            <h2>Expert Tips</h2>
            <ul><li>Use the Help &amp; Learning Center (this section) for step-by-step guides.</li><li>Keep your browser and device updated for best compatibility.</li></ul>'
        ],
        11 => [
            'Best Practices – Full Explanation',
            'Recommended ways to use the program for consistency and efficiency.',
            '<h2>Data Entry and Naming</h2>
            <p>Use <strong>consistent naming</strong> for agents, workers, and accounts (e.g. same spelling and format). Fill required fields and use the same date format everywhere. This keeps search and reports accurate.</p>
            <h2>Regular Tasks</h2>
            <p>Review and update data on a schedule: e.g. worker status weekly, documents when received, accounting reconciliation monthly. Assign clear responsibilities so nothing is missed.</p>
            <h2>Security and Access</h2>
            <p>Do not share passwords. Use roles with the minimum permissions needed. Log out when leaving a shared computer. Admins should review user and permission lists periodically.</p>
            <h2>Using the Program as a Team</h2>
            <p>Document your own procedures (who does what, in which order) and share them with the team. Use the Help &amp; Learning Center for training. Report unclear or missing features so they can be improved or documented.</p>
            <h2>Expert Tips</h2>
            <ul><li>Document team procedures for onboarding and training.</li><li>Share tips with colleagues to keep usage consistent.</li></ul>'
        ],
        12 => [
            'Compliance & Legal – Full Explanation',
            'How to use the program in line with compliance and legal requirements.',
            '<h2>Why This Matters</h2>
            <p>Your business must meet legal and regulatory requirements (e.g. labour, visa, tax, data protection). The RATEB helps you keep records and workflows in one place so you can demonstrate compliance when needed.</p>
            <h2>How the Program Supports Compliance</h2>
            <p>Use the program to: keep <strong>accurate records</strong> (workers, contracts, transactions), track <strong>status and dates</strong> (visas, documents, payments), and generate <strong>reports</strong> for authorities or auditors. Do not delete or alter records that may be needed for audits; use status or notes instead.</p>
            <h2>What You Should Do</h2>
            <ol><li>Read any compliance or legal guidelines your company has provided.</li><li>Use the program as intended: enter data on time, attach documents, and run reports when required.</li><li>If you see a possible compliance risk (e.g. missing document, expired visa), report it through your company channel and follow up in the system.</li></ol>
            <h2>Expert Tips</h2>
            <ul><li>Keep records that may be needed for audits; avoid deleting important history.</li><li>When in doubt about a legal or compliance question, ask your supervisor or legal contact—do not rely on the program alone for legal advice.</li></ul>'
        ],
    ];
}

}

/**
 * Second (extra) tutorial per category – quick tips / checklists.
 * Returns: category_id => [slug, title, overview, content_html]
 */
if (!function_exists('help_center_seed_extra_tutorials')) {

function help_center_seed_extra_tutorials() {
    return [
        1 => ['getting-started-quick-tips', 'Quick Start Checklist', 'A short checklist to get going in the RATEB.', '<h2>Quick Checklist</h2><ol><li>Log in with your credentials.</li><li>Open the Dashboard and check key numbers.</li><li>Use the left menu to open Agent, Workers, or other sections as needed.</li><li>Bookmark the Help &amp; Learning Center for guides.</li></ol><h2>Expert Tip</h2><p>Check Notifications regularly for important alerts.</p>'],
        2 => ['dashboard-quick-tips', 'Dashboard at a Glance', 'Quick reference for what the Dashboard shows and how to use it.', '<h2>What to Look At</h2><ul><li>Summary cards: totals and key metrics.</li><li>Charts: trends over time.</li><li>Quick links: jump to Agents, Workers, Reports.</li></ul><h2>Expert Tip</h2><p>Refresh the page to see the latest data.</p>'],
        3 => ['permissions-quick-tips', 'Permissions Quick Reference', 'Who can do what – a short guide to roles and permissions.', '<h2>Key Points</h2><ul><li>Each user has a role (e.g. Admin, Manager).</li><li>Roles define what menus and actions are visible.</li><li>User management is in System Settings (admin only).</li></ul><h2>Expert Tip</h2><p>Give each role only the permissions it needs.</p>'],
        4 => ['contracts-quick-tips', 'Contracts & Recruitment Checklist', 'Short checklist for contracts and recruitment steps.', '<h2>Checklist</h2><ol><li>Open the relevant section (Agent, Workers, or Contracts).</li><li>Create or edit the contract; link parties and dates.</li><li>Update status as the process moves (e.g. approved, visa issued).</li><li>Use filters to find items that need action.</li></ol>'],
        5 => ['client-quick-tips', 'Adding a New Client (Agent/SubAgent)', 'Short steps to add and manage a client.', '<h2>Steps</h2><ol><li>Go to Agent or SubAgent from the menu.</li><li>Click Add and fill name, contact, phone, email.</li><li>Save and link workers or cases to this client when needed.</li></ol><h2>Expert Tip</h2><p>Keep contact details up to date for smooth communication.</p>'],
        6 => ['worker-quick-tips', 'Adding a Worker – Short Guide', 'Quick steps to register a worker and upload documents.', '<h2>Steps</h2><ol><li>Open Workers and click Add Worker.</li><li>Fill personal data and required fields; select agent if needed.</li><li>Upload documents (ID, visa, contract) in the worker record.</li><li>Set status (e.g. active, suspended) when it changes.</li></ol>'],
        7 => ['accounting-quick-tips', 'Recording a Transaction', 'Quick steps to record income or expense in Accounting.', '<h2>Steps</h2><ol><li>Open Accounting from the menu.</li><li>Create a new transaction; enter date, amount, and accounts.</li><li>Add description and link to agent/case if required.</li><li>Save; balances update automatically.</li></ol><h2>Expert Tip</h2><p>Reconcile accounts regularly.</p>'],
        8 => ['reports-quick-tips', 'Running a Report', 'Quick steps to generate and export a report.', '<h2>Steps</h2><ol><li>Open Reports from the menu.</li><li>Choose report type and set date range or filters.</li><li>Run the report and view on screen.</li><li>Export to Excel or PDF if needed.</li></ol>'],
        9 => ['notifications-quick-tips', 'Managing Notifications', 'How to stay on top of system notifications.', '<h2>Steps</h2><ol><li>Click Notifications (or the bell icon) in the menu.</li><li>Read new alerts and open related records to take action.</li><li>Adjust notification settings if the system allows.</li></ol><h2>Expert Tip</h2><p>Do not ignore critical notifications.</p>'],
        10 => ['troubleshooting-quick-tips', 'Quick Fixes for Common Issues', 'Short fixes for login, blank screen, and missing menus.', '<h2>Quick Fixes</h2><ul><li>Blank page: refresh (F5), clear cache, try another browser.</li><li>Cannot log in: check password, use Forgot password.</li><li>Missing menu: your role may not have permission – contact admin.</li></ul>'],
        11 => ['best-practices-quick-tips', 'Daily Best Practices', 'Short list of habits for consistent use.', '<h2>Habits</h2><ul><li>Use consistent names and data entry.</li><li>Review and update data on a schedule.</li><li>Do not share passwords; log out on shared devices.</li></ul>'],
        12 => ['compliance-quick-tips', 'Compliance Checklist', 'Short checklist for staying compliant.', '<h2>Checklist</h2><ul><li>Keep accurate records; do not delete audit-relevant data.</li><li>Track status and dates (visas, documents).</li><li>Report compliance concerns through the correct channel.</li></ul>'],
    ];
}

}

/**
 * Practitioner guides are keyed by tutorial slug. The category id is resolved from healthcare-practitioners.
 *
 * @return list<array{slug:string,title:string,overview:string,content:string,minutes:int}>
 */
if (!function_exists('help_center_healthcare_practitioners_tutorials')) {

function help_center_healthcare_practitioners_tutorials() {
    return [
        [
            'slug' => 'healthcare-practitioners-guide',
            'title' => 'Healthcare practitioners – Register a practitioner in RATEB ERP',
            'overview' => 'How to open Practitioners, search the list, register an eligible ERP employee, and assign facilities and units. Patient charts stay closed.',
            'minutes' => 6,
            'content' => '<h2>What this screen does</h2>
            <p>In RATEB ERP, open the healthcare system, then Medical workforce, then Practitioners. Register an active HR employee who is linked to an active user of the same company. Enter the license number and specialty, and select at least one facility of that company. A unit can be assigned only after the practitioner is assigned to that unit’s facility.</p>
            <h2>Who can open it</h2>
            <p>Company users need HIS foundation administration. The platform administrator chooses the company first. Company users stay in their own company. This screen does not open patient charts.</p>
            <h2>Steps</h2>
            <ol><li>Open Practitioners.</li><li>Choose the company if you are the platform administrator.</li><li>Choose an eligible employee, enter the license and specialty, select facilities, and save.</li><li>Search by name, code, license, or specialty, and filter by status, facility, or unit.</li><li>Use Update to change license, specialty, or facilities. Use the assignment forms to add or remove a facility or unit. The last facility cannot be removed. A unit from another company, or a unit whose facility is not assigned, is rejected. A facility-limited update keeps facilities outside that access. Deactivate keeps the profile, and it is refused when the practitioner is also assigned outside the user’s facilities.</li></ol>
            <h2>Limits</h2>
            <p>A visiting clinician without an HR employee cannot be registered. Profiles are not created automatically.</p>
            <h2>بالعربية</h2>
            <p>افتح النظام الصحي ثم الممارسين. سجّل موظفاً نشطاً مرتبطاً بمستخدم نشط، وأدخل الترخيص والتخصص، وحدد منشأة من نفس الشركة. مسؤول المنصة يختار الشركة أولاً. الشاشة لا تفتح ملفات المرضى.</p>',
        ],
        [
            'slug' => 'healthcare-practitioners-quick-tips',
            'title' => 'Practitioner setup checklist',
            'overview' => 'Short checklist for registering a practitioner.',
            'minutes' => 5,
            'content' => '<h2>Checklist</h2><ol><li>Confirm the employee is active and linked to a user.</li><li>Open Healthcare, then Practitioners.</li><li>Enter license and specialty and select facilities of the same company.</li><li>Assign a unit only after that facility is assigned.</li><li>Search or filter the list when you need one practitioner.</li><li>Do not expect a patient chart to open.</li></ol>',
        ],
    ];
}

}

/**
 * Clinical workforce overview guides stay in the healthcare-practitioners category.
 * Slugs are separate from practitioner registration guides.
 *
 * @return list<array{slug:string,title:string,overview:string,content:string,minutes:int}>
 */
if (!function_exists('help_center_healthcare_workforce_tutorials')) {

function help_center_healthcare_workforce_tutorials() {
    return [
        [
            'slug' => 'healthcare-workforce-overview',
            'title' => 'Clinical workforce overview in RATEB ERP',
            'overview' => 'How to open the read-only clinical workforce overview. Patient charts stay closed.',
            'minutes' => 5,
            'content' => '<h2>What this screen does</h2>
            <p>In RATEB ERP, open the healthcare system, then Medical workforce, then Clinical workforce. The overview reads employees from HR, registered practitioner profiles from HIS, and existing facility assignments. It distinguishes an employee from a registered practitioner. It does not create records or assign facilities.</p>
            <h2>Who can open it</h2>
            <p>Company users need HIS foundation administration. The platform administrator chooses the company first. Company users stay in their own company. A facility-limited user sees only that facility scope. This screen does not open patient charts.</p>
            <h2>Steps</h2>
            <ol><li>Open Clinical workforce.</li><li>Choose the company if you are the platform administrator.</li><li>Review employees, registered practitioners, and facility assignments.</li><li>Change employees in HR and practitioner profiles on Practitioners.</li></ol>
            <h2>Limits</h2>
            <p>National IDs and salaries are not shown. A visiting clinician without an HR employee is not listed. A new company starts empty.</p>
            <h2>بالعربية</h2>
            <p>افتح النظام الصحي ثم الكادر الطبي. النظرة تعرض الموظفين والممارسين المسجّلين وتعيينات المنشآت دون إنشاء سجلات. مسؤول المنصة يختار الشركة أولاً. لا تُعرض أرقام الهوية أو الرواتب. الشاشة لا تفتح ملفات المرضى.</p>',
        ],
        [
            'slug' => 'healthcare-workforce-access',
            'title' => 'Clinical workforce overview permissions',
            'overview' => 'Who can open the clinical workforce overview and what stays hidden.',
            'minutes' => 4,
            'content' => '<h2>Permissions</h2><ol><li>Confirm the user has HIS foundation administration in that company.</li><li>The platform administrator chooses the company before the overview is shown.</li><li>A company user cannot open another company.</li><li>A facility-limited user sees only that facility.</li><li>Do not grant a clinical permission to review the workforce.</li></ol><h2>بالعربية</h2><p>فتح نظرة الكادر الطبي يتطلب صلاحية إدارة أساس النظام الصحي. مستخدم الشركة لا يرى شركة أخرى. المستخدم المقيّد بمنشأة يرى نطاق تلك المنشأة فقط.</p>',
        ],
    ];
}

}

/**
 * HIS migration credential guide. It stays in the healthcare-practitioners category
 * and tells readers not to paste database passwords into chat.
 *
 * @return list<array{slug:string,title:string,overview:string,content:string,minutes:int}>
 */
if (!function_exists('help_center_healthcare_facility_tutorials')) {

function help_center_healthcare_facility_tutorials() {
    return [
        [
            'slug' => 'healthcare-facility-assignments',
            'title' => 'Facilities, units, and user assignments in RATEB ERP',
            'overview' => 'How to place departments, add locations, and assign, update, or revoke a user unit assignment. Patient charts stay closed.',
            'minutes' => 6,
            'content' => '<h2>What this screen does</h2>
            <p>Open the healthcare system, then Facilities and departments. A medical complex is one company, and each branch is an independently scoped facility. Place an existing HR department in a facility, add a clinic, unit, ward, laboratory, radiology, pharmacy, operating theatre, or emergency department, and assign an active company user to a unit. The list can be filtered by type. The list shows the user name, facility name, and unit name. Update moves the assignment to another unit in the same facility. Revoke removes it. A department name stays in HR. Existing clinic, unit, and ward records stay valid.</p>
            <h2>Who can open it</h2>
            <p>Company users need HIS foundation administration. The platform administrator chooses the company first. Company users stay in their own company. This permission is separate from clinical chart and patient-record permissions and does not open a patient chart.</p>
            <h2>Steps</h2>
            <ol><li>Open Facilities and departments.</li><li>Choose the company if you are the platform administrator.</li><li>Place the department, add a location if needed, and assign a user.</li><li>Update or revoke the assignment.</li></ol>
            <h2>بالعربية</h2>
            <p>افتح النظام الصحي ثم المنشآت والأقسام. ضع القسم، وأضف الموقع، وعيّن المستخدم. القائمة تعرض الأسماء. يمكن تحديث التعيين أو إلغاؤه. مسؤول المنصة يختار الشركة أولاً. الشاشة لا تفتح ملفات المرضى.</p>',
        ],
        [
            'slug' => 'healthcare-facility-access',
            'title' => 'Facility and unit assignment permissions',
            'overview' => 'Who can set up facilities and assign users, and why that permission does not open a patient chart.',
            'minutes' => 4,
            'content' => '<h2>Permissions</h2><ol><li>Company users need HIS foundation administration.</li><li>The platform administrator chooses the company before a save.</li><li>A company user cannot change another company.</li><li>Do not grant a clinical permission to set up units.</li></ol><h2>بالعربية</h2><p>إعداد المنشآت يتطلب صلاحية إدارة أساس النظام الصحي. مسؤول المنصة يختار الشركة أولاً. مستخدم الشركة لا يعدّل شركة أخرى. لا تُمنح صلاحية سريرية لإعداد الوحدات.</p>',
        ],
        [
            'slug' => 'healthcare-his-company-scope',
            'title' => 'Documents, approvals, master data, and audit for one company',
            'overview' => 'How the platform administrator chooses a company, and how company users stay in their own company. Audit shows user names. Patient charts stay closed.',
            'minutes' => 5,
            'content' => '<h2>What these screens do</h2>
            <p>Open the healthcare system, then Documents, Approvals, Master data, or Audit. The platform administrator chooses a company and then manages only that company’s records. A company user stays in their own company. The server rejects another company. The audit trail shows the user name when the ERP identity is available. Clinical files and patient charts stay closed.</p>
            <h2>Steps</h2>
            <ol><li>Open the screen.</li><li>Choose the company if you are the platform administrator.</li><li>Review or manage only that company’s records.</li><li>On Audit, read the user name. Do not expect the stored chain to change.</li></ol>
            <h2>بالعربية</h2>
            <p>افتح النظام الصحي ثم المستندات أو الموافقات أو البيانات الرئيسية أو التدقيق. مسؤول المنصة يختار الشركة أولاً ثم يدير سجلات تلك الشركة فقط. مستخدم الشركة يبقى في شركته. سجل التدقيق يعرض اسم المستخدم عند توفر الهوية. الملفات السريرية تبقى مغلقة.</p>',
        ],
        [
            'slug' => 'healthcare-his-shared-foundation',
            'title' => 'Healthcare shared foundation in RATEB ERP',
            'overview' => 'How Shared foundation lists administrative healthcare screens. Companies and branches stay in the ERP. Patient charts stay closed.',
            'minutes' => 5,
            'content' => '<h2>What this screen does</h2>
            <p>Open the healthcare system, then Shared foundation. The page lists the administrative screens the account can open and the permission for each screen. A medical complex is one company, and each branch is an independently scoped facility. Facilities, documents, notifications, approvals, master data, and audit are administrative. Clinical charts stay closed.</p>
            <h2>Steps</h2>
            <ol><li>Open Shared foundation.</li><li>Review the allowed screens.</li><li>Open Facilities to place departments and assign users.</li><li>Do not use these screens to open a patient chart.</li></ol>
            <h2>بالعربية</h2>
            <p>افتح النظام الصحي ثم الأساس المشترك. الشاشة تعرض الشاشات الإدارية المسموحة وصلاحية كل شاشة. الشركة هي المستأجر والفرع هو المنشأة. الملفات السريرية تبقى مغلقة.</p>',
        ],
        [
            'slug' => 'healthcare-his-notifications',
            'title' => 'Healthcare system notifications in RATEB ERP',
            'overview' => 'How to open the personal healthcare notification inbox, filter notices, and mark them read. Patient charts stay closed.',
            'minutes' => 4,
            'content' => '<h2>What this screen does</h2>
            <p>Open the healthcare system, then Notifications. The inbox is personal and shows administrative notices for facilities the user can access. Filter by category or read state, open a related record when a link is shown, and mark one notice or all notices as read. The platform administrator does not see a company inbox. A notification does not open a patient chart.</p>
            <h2>بالعربية</h2>
            <p>افتح النظام الصحي ثم الإشعارات. الصندوق شخصي ويعرض التنبيهات الإدارية للمنشآت المسموحة. يمكن التصفية وتعليم الإشعار كمقروء. مسؤول المنصة لا يرى صندوق شركة. الإشعار لا يفتح ملف مريض.</p>',
        ],
        [
            'slug' => 'healthcare-his-cost-center-mapping',
            'title' => 'Healthcare cost center mapping in RATEB ERP',
            'overview' => 'How to map healthcare organizational units to ERP cost centers, edit a mapping, and deactivate or reactivate it. Patient charts stay closed.',
            'minutes' => 5,
            'content' => '<h2>What this screen does</h2>
            <p>Cost center mapping links an existing ERP cost center to an organizational unit in one healthcare facility. All nine unit types can be mapped: department, clinic, unit, ward, laboratory, radiology, pharmacy, operating theatre, and emergency department. Each unit can have one active mapping. The mapping is stored in the ERP and does not create cost centers, post journal entries, or open a patient chart.</p>
            <h2>Who can open it</h2>
            <p>Open Accounting, then Cost center mapping. Viewing needs accounting view permission. Adding, editing, deactivating, and reactivating need accounting manage permission. The healthcare system menu also lists the screen under Insurance and revenue cycle for users with the HIS Billing Finalize permission. Company users stay in their own company and their allowed facilities. The platform administrator chooses the company first.</p>
            <h2>Steps</h2>
            <ol><li>Choose the facility, then choose one of its active organizational units.</li><li>Choose a company-wide cost center or a cost center of that facility, then select Add mapping.</li><li>To change a mapping, select Edit, choose the unit or cost center, and save.</li><li>From Edit, select Deactivate to stop the mapping or Activate to restore it.</li></ol>
            <h2>بالعربية</h2>
            <p>ربط مراكز التكلفة يربط مركز تكلفة موجوداً في نظام رتب بوحدة تنظيمية داخل منشأة صحية واحدة. يمكن ربط الأنواع التسعة: القسم والعيادة والوحدة والجناح والمختبر والأشعة والصيدلية وغرفة العمليات وقسم الطوارئ. لكل وحدة ربط نشط واحد. يُحفظ الربط في نظام رتب ولا ينشئ مراكز تكلفة ولا يرحّل قيوداً محاسبية ولا يفتح ملف مريض.</p>
            <p>افتح المحاسبة ثم ربط مراكز التكلفة. العرض يحتاج صلاحية عرض المحاسبة. الإضافة والتعديل والإيقاف وإعادة التفعيل تحتاج صلاحية إدارة المحاسبة. تظهر الشاشة أيضاً في قائمة النظام الصحي ضمن التأمين ودورة الإيرادات لمن لديه صلاحية اعتماد فوترة النظام الصحي. مستخدم الشركة يبقى في شركته ومنشآته المسموحة. مسؤول المنصة يختار الشركة أولاً.</p>
            <ol><li>اختر المنشأة ثم إحدى وحداتها التنظيمية النشطة.</li><li>اختر مركز تكلفة عاماً للشركة أو تابعاً لتلك المنشأة ثم اضغط إضافة ربط.</li><li>لتغيير الربط اضغط تعديل واختر الوحدة أو مركز التكلفة ثم احفظ.</li><li>من شاشة التعديل اضغط إيقاف لإيقاف الربط أو تفعيل لإعادة تفعيله.</li></ol>',
        ],
        [
            'slug' => 'healthcare-his-cost-center-report',
            'title' => 'Healthcare cost center report in RATEB ERP',
            'overview' => 'How to read revenue, expenses, and net result by facility and department, compare them, and export the report. Patient charts stay closed.',
            'minutes' => 5,
            'content' => '<h2>What this report shows</h2>
            <p>The healthcare cost center report shows revenue, expenses, and the net result of each cost center by company, facility, branch, department, and organizational unit. Amounts come only from posted ERP journal lines on revenue and expense accounts. The active HIS mapping adds the department and unit. Each journal line is counted once. When several units share one cost center, that cost center appears once as shared.</p>
            <h2>Who can open it</h2>
            <p>Open Accounting reports, then Healthcare cost center report, or use the link on the Cost center mapping screen. Viewing needs accounting view permission. Excel and PDF export need report export permission. Company users see only their own company and their allowed facilities. The platform administrator can view one company or all companies.</p>
            <h2>Steps</h2>
            <ol><li>Choose a fiscal period or a date range.</li><li>Filter by facility, department, or cost center, then select Filter.</li><li>Review the totals and the facility and department comparisons.</li><li>Select Details on a row to see its journal lines.</li><li>Select Export Excel or Export PDF to download the current view.</li></ol>
            <h2>بالعربية</h2>
            <p>يعرض تقرير مراكز التكلفة الصحية الإيرادات والمصروفات وصافي النتيجة لكل مركز تكلفة حسب الشركة والمنشأة والفرع والقسم والوحدة التنظيمية. تأتي المبالغ فقط من بنود القيود المرحّلة في نظام رتب على حسابات الإيرادات والمصروفات. يضيف ربط HIS النشط القسم والوحدة. يُحتسب كل بند قيد مرة واحدة. إذا اشتركت عدة وحدات في مركز تكلفة واحد يظهر المركز مرة واحدة كمركز مشترك.</p>
            <p>افتح التقارير المحاسبية ثم تقرير مراكز التكلفة الصحية، أو استخدم الرابط في شاشة ربط مراكز التكلفة. العرض يحتاج صلاحية عرض المحاسبة. التصدير إلى Excel وPDF يحتاج صلاحية تصدير التقارير. يرى مستخدم الشركة شركته ومنشآته المسموحة فقط. يستطيع مسؤول المنصة عرض شركة واحدة أو جميع الشركات.</p>
            <ol><li>اختر فترة مالية أو نطاقاً للتاريخ.</li><li>صفِّ حسب المنشأة أو القسم أو مركز التكلفة ثم اضغط تصفية.</li><li>راجع الإجماليات ومقارنة المنشآت ومقارنة الأقسام.</li><li>اضغط التفاصيل في أحد الصفوف لعرض بنود قيوده.</li><li>اضغط تصدير Excel أو تصدير PDF لتنزيل العرض الحالي.</li></ol>',
        ],
        [
            'slug' => 'healthcare-his-cost-allocation',
            'title' => 'Healthcare cost allocation in RATEB ERP',
            'overview' => 'How to allocate expenses to medical departments and units, review the calculation, and post the resulting journal entry. Patient charts stay closed.',
            'minutes' => 6,
            'content' => '<h2>What this screen does</h2>
            <p>Healthcare cost allocation moves posted expenses from a source cost center to mapped medical departments and units in the same facility. Direct allocation sends the full amount to one unit. Proportional allocation splits it by fixed percentages, a custom driver such as headcount or floor area, each unit revenue, or equal shares. Each run creates a draft journal entry in the existing ledger that credits the source cost center and debits the receiving cost centers on the same expense accounts.</p>
            <h2>Who can open it</h2>
            <p>Open Accounting, then Healthcare cost allocation. Viewing needs accounting view permission. Creating rules, executing, and cancelling need accounting manage permission. Company users stay in their own company and their allowed facilities. The platform administrator chooses one company first. Each rule stays in one facility. The journal stays a draft until accounting approves and posts it, and an allocation journal is not allocated again. Unbranched company-wide costs can be allocated by the platform administrator or a company user who can access every facility.</p>
            <h2>Steps</h2>
            <ol><li>Choose the facility and create a rule with a source cost center, a method, and the receiving units.</li><li>Open the rule, choose a fiscal period, and select Preview allocation.</li><li>Review the basis, shares, amounts, source lines, and the planned journal entry.</li><li>Select Create draft journal entry.</li><li>Open the resulting journal entry to submit it for approval and post it.</li></ol>
            <h2>بالعربية</h2>
            <p>ينقل توزيع التكاليف الصحية المصروفات المرحّلة من مركز تكلفة مصدر إلى الأقسام والوحدات الطبية المرتبطة في المنشأة نفسها. التوزيع المباشر يرسل كامل المبلغ إلى وحدة واحدة. التوزيع النسبي يقسمه وفق نسب ثابتة أو معيار مخصص مثل عدد الموظفين أو المساحة أو إيرادات كل وحدة أو حصص متساوية. ينشئ كل تنفيذ قيد يومية مسودة في دفتر الأستاذ الحالي يجعل مركز التكلفة المصدر دائناً ومراكز التكلفة المستلمة مدينة على حسابات المصروفات نفسها.</p>
            <p>افتح المحاسبة ثم توزيع التكاليف الصحية. العرض يحتاج صلاحية عرض المحاسبة. إنشاء القواعد والتنفيذ والإلغاء تحتاج صلاحية إدارة المحاسبة. يبقى مستخدم الشركة في شركته ومنشآته المسموحة. يختار مسؤول المنصة شركة واحدة أولاً.</p>
            <ol><li>اختر المنشأة وأنشئ قاعدة بمركز تكلفة مصدر وطريقة والوحدات المستلمة.</li><li>افتح القاعدة واختر فترة مالية ثم اضغط معاينة التوزيع.</li><li>راجع الأساس والنسب والمبالغ وبنود المصدر والقيد المخطط.</li><li>اضغط إنشاء قيد مسودة.</li><li>افتح القيد الناتج لإرساله للاعتماد وترحيله.</li></ol>',
        ],
        [
            'slug' => 'healthcare-his-interdepartment',
            'title' => 'Interdepartmental healthcare entries in RATEB ERP',
            'overview' => 'How to move an amount between two mapped medical units, submit the draft journal for approval, and reverse a posted entry. Patient charts stay closed.',
            'minutes' => 5,
            'content' => '<h2>What this screen does</h2>
            <p>Interdepartmental healthcare entries move an amount between two mapped medical units in the same facility. An expense debits the receiving unit cost center and credits the sending unit cost center. Revenue does the reverse. Each entry creates a draft journal in the existing ledger.</p>
            <h2>Who can open it</h2>
            <p>Open Accounting, then Interdepartmental healthcare entries. Viewing needs accounting view permission. Creating, submitting for approval, cancelling, and reversing need accounting manage permission. Posting stays on the existing journal approval flow. Company users stay in their own company and their allowed facilities. The platform administrator chooses one company first.</p>
            <h2>Steps</h2>
            <ol><li>Choose the facility, then the sending unit and the receiving unit.</li><li>Choose the revenue or expense account and enter the amount, date, and description.</li><li>Select Create draft journal entry and review the journal lines.</li><li>Select Submit for approval, then post the journal from the journal entries screen.</li><li>After posting, create a reversing draft with a date in an open period.</li></ol>
            <h2>بالعربية</h2>
            <p>تنقل قيود التوزيع بين الأقسام مبلغاً بين وحدتين طبيتين مرتبطتين في المنشأة نفسها. المصروف يجعل مركز تكلفة الوحدة المستلمة مديناً ومركز تكلفة الوحدة المرسلة دائناً. الإيراد يعكس ذلك. ينشئ كل قيد مسودة في دفتر الأستاذ الحالي.</p>
            <p>افتح المحاسبة ثم قيود التوزيع بين الأقسام. العرض يحتاج صلاحية عرض المحاسبة. الإنشاء والإرسال للاعتماد والإلغاء والعكس تحتاج صلاحية إدارة المحاسبة. الترحيل يبقى في مسار اعتماد القيود الحالي.</p>
            <ol><li>اختر المنشأة ثم الوحدة المرسلة والوحدة المستلمة.</li><li>اختر حساب الإيراد أو المصروف وأدخل المبلغ والتاريخ والبيان.</li><li>اضغط إنشاء قيد مسودة وراجع بنود القيد.</li><li>اضغط إرسال للاعتماد، ثم رحّل القيد من شاشة القيود.</li><li>بعد الترحيل أنشئ مسودة عكسية بتاريخ داخل فترة مفتوحة.</li></ol>',
        ],
        [
            'slug' => 'healthcare-his-cost-center-budget',
            'title' => 'Healthcare cost center budget in RATEB ERP',
            'overview' => 'How to set a yearly budget for a mapped healthcare cost center and compare it with posted amounts. Patient charts stay closed.',
            'minutes' => 5,
            'content' => '<h2>What this screen does</h2>
            <p>The healthcare cost center budget sets an amount for each cost center mapped to a medical unit in one facility and one fiscal period, then compares the approved amount with posted revenue and expenses. Comparison reports cover the facility, the medical unit, and the cost center. The existing account budget stays unchanged.</p>
            <h2>Who can open it</h2>
            <p>Open Accounting, then Healthcare cost center budget. Viewing needs accounting view permission. Saving needs accounting manage permission. Company users stay in their own company and their allowed facilities. The platform administrator chooses one company first.</p>
            <h2>Steps</h2>
            <ol><li>Choose the facility and the fiscal year.</li><li>Choose the mapped cost center and the revenue or expense account, and enter the amount.</li><li>Save the budget.</li><li>Review the budget, the actual amount, and the variance.</li></ol>
            <h2>بالعربية</h2>
            <p>تضع ميزانية مراكز التكلفة الصحية ميزانية سنوية لكل مركز تكلفة مرتبط بوحدة طبية في منشأة واحدة، وتقارنها بالإيرادات والمصروفات المرحّلة. ميزانية الحساب الحالية تبقى على مستوى الحساب والسنة ولا تتغير.</p>
            <p>افتح المحاسبة ثم ميزانية مراكز التكلفة الصحية. العرض يحتاج صلاحية عرض المحاسبة. الحفظ يحتاج صلاحية إدارة المحاسبة.</p>
            <ol><li>اختر المنشأة والسنة المالية.</li><li>اختر مركز التكلفة المرتبط وحساب الإيراد أو المصروف وأدخل المبلغ.</li><li>احفظ الميزانية.</li><li>راجع الميزانية والمبلغ الفعلي والفرق.</li></ol>',
        ],
        [
            'slug' => 'healthcare-his-service-catalog',
            'title' => 'Healthcare service catalog in RATEB ERP',
            'overview' => 'How to add a company service before pricing it. Patient charts stay closed.',
            'minutes' => 4,
            'content' => '<h2>What this screen does</h2>
            <p>The service catalog stores company services with a code, a name, and an optional category from master data. Scheduling, ordering, and billing will share these services later. This screen does not capture charges or create an invoice. An existing service can be opened to correct its name or category. The code stays the same.</p>
            <h2>Who can open it</h2>
            <p>Open the healthcare system, then Service catalog. Management needs foundation administration permission. The platform administrator chooses one company first.</p>
            <h2>Steps</h2>
            <ol><li>Open the healthcare system, then Service catalog.</li><li>Add a code, a name, and an optional category.</li><li>Open an existing service to correct its name or category. The code stays the same.</li><li>Save the service, or deactivate it when needed.</li></ol>
            <h2>بالعربية</h2>
            <p>دليل الخدمات الصحية يحفظ خدمات الشركة. لا يلتقط رسوماً ولا ينشئ فاتورة. يمكن فتح خدمة قائمة لتصحيح الاسم أو التصنيف، ويبقى الرمز كما هو.</p>
            <ol><li>افتح النظام الصحي ثم دليل الخدمات.</li><li>أضف رمزاً واسماً وتصنيفاً اختيارياً.</li><li>افتح خدمة قائمة لتصحيح الاسم أو التصنيف. يبقى الرمز كما هو.</li><li>احفظ الخدمة أو عطّلها عند الحاجة.</li></ol>',
        ],
        [
            'slug' => 'healthcare-his-price-list',
            'title' => 'Facility price list in RATEB ERP',
            'overview' => 'How to set a facility price by service and payer class. Invoices stay in ERP.',
            'minutes' => 4,
            'content' => '<h2>What this screen does</h2>
            <p>The price list sets a facility price for each service and payer class. The two classes are cash and insurance. The amount is stored in SAR before tax. ERP applies tax later when the invoice is issued.</p>
            <h2>Who can open it</h2>
            <p>Open the healthcare system, then Price list. Viewing is available to foundation administration or billing finalize. Saving needs foundation administration permission.</p>
            <h2>Steps</h2>
            <ol><li>Open the healthcare system, then Price list.</li><li>Choose the facility, the service, and the payer class.</li><li>Enter the amount in SAR and save the price.</li></ol>
            <h2>بالعربية</h2>
            <p>قائمة أسعار المنشأة تحدد سعراً لكل خدمة وتصنيف دافع. لا تصدر فاتورة من هذه الشاشة.</p>
            <ol><li>افتح النظام الصحي ثم قائمة الأسعار.</li><li>اختر المنشأة والخدمة وتصنيف الدافع.</li><li>أدخل المبلغ بالريال واحفظ السعر.</li></ol>',
        ],
        [
            'slug' => 'healthcare-his-clinical-inventory',
            'title' => 'Clinical inventory readiness in RATEB ERP',
            'overview' => 'How to review ERP items, batches, quantities, and expiry. The screen does not dispense or change stock.',
            'minutes' => 4,
            'content' => '<h2>What this screen does</h2>
            <p>Clinical inventory readiness shows ERP inventory items, batches, quantities, and expiry dates for one company. Expired stock and stock that expires within 30 days are marked. The screen does not dispense, adjust, or move stock, and it does not open a patient chart.</p>
            <h2>Who can open it</h2>
            <p>Open the healthcare system, then Clinical inventory. Viewing needs foundation administration permission. The platform administrator chooses the company first. A company user stays in that company and the allowed facilities.</p>
            <h2>Steps</h2>
            <ol><li>Open the healthcare system, then Clinical inventory.</li><li>Choose the company if you are the platform administrator.</li><li>Review items, batches, quantities, and expiry.</li><li>Use the ERP inventory, warehouse, and batch links when stock must be changed.</li></ol>
            <h2>بالعربية</h2>
            <p>جاهزية المخزون السريري تعرض أصناف نظام رتب والدفعات والكميات والصلاحية. لا تصرف ولا تعدّل المخزون ولا تفتح ملف مريض.</p>
            <ol><li>افتح النظام الصحي ثم مخزون المستلزمات.</li><li>اختر الشركة إن كنت مسؤول المنصة.</li><li>راجع الأصناف والدفعات والكميات والصلاحية.</li></ol>',
        ],
        [
            'slug' => 'healthcare-his-patient-registry',
            'title' => 'Patient registry in RATEB ERP',
            'overview' => 'How to register and search a patient, issue an MRN, and block a duplicate identity. The screen does not open a clinical chart.',
            'minutes' => 5,
            'content' => '<h2>What this screen does</h2>
            <p>The patient registry stores identity for one company and issues a medical record number that is never reused. Silent create is blocked when National ID, Iqama, or passport matches, or when name, date of birth, and mobile match. The screen does not open a clinical chart or capture charges.</p>
            <h2>Who can open it</h2>
            <p>Open the healthcare system, then Patients. Viewing needs patient read permission. Registering and updating need patient write permission. The platform administrator chooses the company first.</p>
            <h2>Steps</h2>
            <ol><li>Open the healthcare system, then Patients.</li><li>Choose the company if you are the platform administrator.</li><li>Search by MRN, name, mobile, or identifier.</li><li>Register a new patient, or open the existing record if a match appears.</li></ol>
            <h2>بالعربية</h2>
            <p>سجل المرضى يحفظ هوية المريض ويصدر رقم ملف طبي. يُرفض الإنشاء عند وجود مطابقة. لا تفتح الشاشة ملفاً سريرياً.</p>',
        ],
        [
            'slug' => 'healthcare-his-encounters',
            'title' => 'Encounters in RATEB ERP',
            'overview' => 'How to open an encounter for an active patient and move its status. The encounter number is the reference for a later charge.',
            'minutes' => 5,
            'content' => '<h2>What this screen does</h2>
            <p>Encounters open a visit for an active patient at one facility. Status moves from planned to arrived to in progress to finished, and a visit can be cancelled before it finishes. The encounter number is the reference for a later charge. The screen does not write notes, diagnoses, or orders, and it does not post an invoice.</p>
            <h2>Who can open it</h2>
            <p>Open the healthcare system, then Encounters. Management needs encounter manage permission. The platform administrator chooses the company first. A facility-limited user sees only that facility’s encounters.</p>
            <h2>Steps</h2>
            <ol><li>Open the healthcare system, then Encounters.</li><li>Choose the company if you are the platform administrator.</li><li>Choose the patient, the facility, and the encounter type, then open the encounter.</li><li>Update the status when the patient arrives or the visit ends.</li></ol>
            <h2>بالعربية</h2>
            <p>الزيارات تفتح زيارة لمريض نشط في منشأة واحدة. رقم الزيارة مرجع الرسم لاحقاً. لا ترحّل الشاشة فاتورة.</p>',
        ],
        [
            'slug' => 'healthcare-his-charge-capture',
            'title' => 'Cash charge capture in RATEB ERP',
            'overview' => 'How to capture a cash charge for an arrived, in-progress, or finished encounter from the facility cash price.',
            'minutes' => 4,
            'content' => '<h2>What this screen does</h2>
            <p>Charge capture records a cash charge for an arrived, in-progress, or finished encounter. The amount is copied from the active facility cash price. The screen shows the medical record number and name only. It does not open a chart or post an ERP invoice.</p>
            <h2>Who can open it</h2>
            <p>Open the healthcare system, then Charge capture. Capture needs billing finalize permission. The platform administrator chooses the company first.</p>
            <h2>Steps</h2>
            <ol><li>Open the healthcare system, then Charge capture.</li><li>Choose the company if you are the platform administrator.</li><li>Choose the encounter, the service, and the quantity, then capture the charge.</li></ol>
            <h2>بالعربية</h2>
            <p>تسجيل الرسوم النقدية يلتقط رسماً نقدياً من السعر النقدي للمنشأة. لا ترحّل الشاشة فاتورة ولا تفتح ملفاً سريرياً.</p>',
        ],
        [
            'slug' => 'healthcare-his-roles',
            'title' => 'Healthcare roles and permission boundaries',
            'overview' => 'The ten tenant healthcare roles, foundation administration, and audit view. Clinical chart permissions do not open a chart in this phase.',
            'minutes' => 6,
            'content' => '<h2>Roles and permissions</h2>
            <p>Healthcare roles are tenant roles. The templates are physician, nurse, pharmacist, laboratory, radiologist, receptionist, insurance, accountant, department manager, and system administrator. Foundation administration opens administrative setup screens. Audit view opens the audit trail. Clinical chart permissions are registered and do not open a chart in this phase. The super-admin flag does not grant silent access to company records. A global role cannot carry healthcare permissions.</p>
            <h2>بالعربية</h2>
            <p>أدوار النظام الصحي أدوار مستأجر. إدارة الأساس تفتح شاشات الإعداد الإداري. عرض التدقيق يفتح سجل التدقيق. صلاحيات الملف السريري لا تفتح ملفاً في هذه المرحلة. علم المشرف العام لا يمنح وصولاً صامتاً. الدور العام لا يحمل صلاحيات النظام الصحي.</p>',
        ],
    ];
}

}

if (!function_exists('help_center_his_migration_credential_tutorials')) {

function help_center_his_migration_credential_tutorials() {
    return [
        [
            'slug' => 'healthcare-his-migration-credentials',
            'title' => 'HIS migration credentials stay out of chat',
            'overview' => 'HIS schema migration uses a separate database account supplied only in the operator shell.',
            'minutes' => 4,
            'content' => '<h2>Operator session</h2><p>The HIS migration runner reads the migrator username and password only from the operator command session. The environment file and deploy do not supply them. A dry-run that stops with his_migrator_user_required means that session has not exported the migrator username. That error alone does not prove the database account is missing.</p><h2>Do not</h2><p>Do not paste a database password into chat. Do not use the HIS application account for migration, and do not grant that account migration privileges.</p><h2>بالعربية</h2><p>حساب ترحيل النظام الصحي يُصدَّر في جلسة الأمر فقط. لا تلصق كلمة مرور قاعدة البيانات في المحادثة. لا تستخدم حساب التطبيق للترحيل.</p>',
        ],
    ];
}

}
