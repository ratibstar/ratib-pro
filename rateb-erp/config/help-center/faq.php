<?php
declare(strict_types=1);

/**
 * Help Center FAQ entries (global + per-module optional).
 *
 * @return list<array{id:string,module:?string,q_ar:string,q_en:string,a_ar:string,a_en:string,keywords:list<string>}>
 */
return [
    [
        'id' => 'faq-search-help',
        'module' => null,
        'q_ar' => 'كيف أبحث داخل مركز المساعدة؟',
        'q_en' => 'How do I search the Help Center?',
        'a_ar' => 'استخدم مربع البحث في أعلى صفحة مركز المساعدة واكتب بالعربي أو الإنجليزي. تظهر النتائج أثناء الكتابة.',
        'a_en' => 'Use the search box at the top of the Help Center and type in Arabic or English. Results appear as you type.',
        'keywords' => ['بحث', 'search', 'مساعدة'],
    ],
    [
        'id' => 'faq-permissions',
        'module' => null,
        'q_ar' => 'لماذا لا أرى بعض الشروحات؟',
        'q_en' => 'Why am I missing some articles?',
        'a_ar' => 'بعض الشروحات تظهر حسب صلاحياتك (مستخدم / مدير / مسؤول). تواصل مع المسؤول إن احتجت وصولاً إضافياً.',
        'a_en' => 'Some articles are gated by your role (user / manager / admin). Ask your administrator if you need more access.',
        'keywords' => ['صلاحيات', 'permissions', 'دور'],
    ],
    [
        'id' => 'faq-purchase-request',
        'module' => 'purchases',
        'q_ar' => 'ما الفرق بين طلب الشراء وأمر الشراء؟',
        'q_en' => 'What is the difference between a PR and a PO?',
        'a_ar' => 'طلب الشراء هو حاجة داخلية تحتاج موافقة. أمر الشراء هو التزام رسمي مع المورد بعد الاختيار.',
        'a_en' => 'A purchase request is an internal need awaiting approval. A purchase order is a formal commitment to the supplier.',
        'keywords' => ['طلب شراء', 'أمر شراء', 'PR', 'PO'],
    ],
    [
        'id' => 'faq-inventory-audit',
        'module' => 'inventory',
        'q_ar' => 'متى أستخدم الجرد ومتى التسوية؟',
        'q_en' => 'When do I use audit vs adjustment?',
        'a_ar' => 'الجرد يعد الكميات الفعلية. التسوية تصحح الفروقات بعد الجرد أو عند اكتشاف خطأ.',
        'a_en' => 'An audit counts physical stock. An adjustment corrects differences after audit or when an error is found.',
        'keywords' => ['جرد', 'تسوية', 'audit', 'adjustment'],
    ],
    [
        'id' => 'faq-oversight-platform',
        'module' => 'admin-oversight',
        'q_ar' => 'لماذا لا تظهر مراقبة الإدارة في مركز المساعدة على نطاق الشركة؟',
        'q_en' => 'Why is Admin oversight missing from Help on the company host?',
        'a_ar' => 'شروحات مراقبة الإدارة تظهر فقط على منصة rateb.sa لأنها أداة سوبر أدمن للمنصة وليست جزءاً من لوحة الشركة المستأجرة.',
        'a_en' => 'Admin oversight guides appear only on rateb.sa. They are a platform Super Admin tool, not part of the tenant company console.',
        'keywords' => ['مراقبة الإدارة', 'المنصة', 'rateb.sa', 'oversight'],
    ],
    [
        'id' => 'faq-his-practitioner-employee',
        'module' => 'his',
        'q_ar' => 'لماذا لا يظهر الموظف في قائمة الممارسين؟',
        'q_en' => 'Why is an employee missing from the practitioner list?',
        'a_ar' => 'القائمة تعرض موظفاً نشطاً في نفس الشركة ومرتبطاً بمستخدم نشط، ولم يُسجَّل له ملف ممارس بعد. الموظف غير النشط أو بلا حساب مستخدم لا يظهر.',
        'a_en' => 'The list shows an active employee of the same company who is linked to an active user and does not already have a practitioner profile. An inactive employee, or an employee with no user account, is not listed.',
        'keywords' => ['ممارس', 'موظف', 'practitioner', 'employee'],
    ],
    [
        'id' => 'faq-his-workforce-overview',
        'module' => 'his',
        'q_ar' => 'ماذا تعرض نظرة الكادر الطبي؟',
        'q_en' => 'What does the clinical workforce overview show?',
        'a_ar' => 'تعرض موظفي الشركة من الموارد البشرية، والممارسين المسجّلين في النظام الصحي، وتعيينات المنشآت الموجودة. تميّز الموظف عن الممارس المسجّل. لا تنشئ سجلات ولا تعرض رقم الهوية أو الراتب ولا تفتح ملفات المرضى.',
        'a_en' => 'It shows company employees from HR, registered HIS practitioner profiles, and existing facility assignments. It distinguishes an employee from a registered practitioner. It does not create records, show national IDs or salaries, or open patient charts.',
        'keywords' => ['كادر طبي', 'نظرة الكادر', 'workforce overview', 'clinical workforce'],
    ],
    [
        'id' => 'faq-his-migration-credentials',
        'module' => 'his',
        'q_ar' => 'لماذا يتوقف ترحيل النظام الصحي عند his_migrator_user_required؟',
        'q_en' => 'Why does HIS migration stop with his_migrator_user_required?',
        'a_ar' => 'المشغّل يصدّر اسم حساب الترحيل وكلمته في جلسة الأمر فقط. ملف البيئة والنشر لا يحمّلان هذين المتغيرين. غيابهما من جلسة الدخول متوقع ولا يثبت أن حساب الترحيل غير موجود. لا يُستخدم حساب تطبيق النظام الصحي للترحيل.',
        'a_en' => 'The operator exports the migrator username and password in the command session only. The environment file and deploy do not load those two variables. Their absence from the login session is expected and does not prove the migrator account is missing. The HIS application account is not used for migration.',
        'keywords' => ['his_migrator_user_required', 'ترحيل النظام الصحي', 'migrator credentials'],
    ],
    [
        'id' => 'faq-his-facility-assignment',
        'module' => 'his',
        'q_ar' => 'كيف أعيّن مستخدماً لوحدة في منشأة؟',
        'q_en' => 'How do I assign a user to a unit in a facility?',
        'a_ar' => 'افتح النظام الصحي ثم المنشآت والأقسام، أو الأساس المشترك ثم المنشآت. اختر الشركة إن كنت مسؤول المنصة، ثم المنشأة. عيّن مستخدماً نشطاً من الشركة إلى وحدة نشطة. القائمة تعرض اسم المستخدم واسم المنشأة واسم الوحدة. يمكن تحديث التعيين إلى وحدة أخرى في المنشأة نفسها أو إلغاؤه. اسم القسم يبقى في الموارد البشرية. الصلاحية المطلوبة هي إدارة أساس النظام الصحي، وهي لا تفتح ملف مريض.',
        'a_en' => 'Open the healthcare system, then Facilities and departments, or Shared foundation and then Facilities. Choose the company if you are the platform administrator, then choose the facility. Assign an active user of that company to an active unit. The list shows the user name, facility name, and unit name. The assignment can be moved to another unit in the same facility or revoked. A department name stays in HR. The required permission is HIS foundation administration, and it does not open a patient chart.',
        'keywords' => ['تعيين وحدة', 'منشأة', 'عيادة', 'unit assignment', 'facility', 'clinic'],
    ],
    [
        'id' => 'faq-his-company-scope',
        'module' => 'his',
        'q_ar' => 'كيف يدير مسؤول المنصة مستندات شركة أو موافقاتها أو بياناتها أو تدقيقها؟',
        'q_en' => 'How does the platform administrator manage one company’s documents, approvals, master data, or audit?',
        'a_ar' => 'افتح النظام الصحي ثم المستندات أو الموافقات أو البيانات الرئيسية أو التدقيق. اختر الشركة أولاً. الشاشة تعرض سجلات تلك الشركة فقط. مستخدم الشركة يبقى في شركته، والخادم يرفض شركة أخرى. سجل التدقيق يعرض اسم المستخدم عندما تكون الهوية متاحة. هذه الشاشات لا تفتح ملف مريض.',
        'a_en' => 'Open the healthcare system, then Documents, Approvals, Master data, or Audit. Choose the company first. The screen shows only that company’s records. A company user stays in their own company, and the server rejects another company. The audit trail shows the user name when the identity is available. These screens do not open a patient chart.',
        'keywords' => ['اختيار شركة', 'مستندات', 'موافقات', 'تدقيق', 'company selector', 'audit user name'],
    ],
];
