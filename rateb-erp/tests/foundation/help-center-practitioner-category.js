'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const repo = path.resolve(__dirname, '../../..');
const categories = JSON.parse(process.argv[2] || '[]');
const healthcareId = String(process.argv[3] || '');
const unrelatedId = process.argv[4] ? String(process.argv[4]) : '';

const context = { console };
context.window = context;
context.global = context;
vm.createContext(context);
vm.runInContext(
    fs.readFileSync(path.join(repo, 'js/help-center/help-center-builtin-content.js'), 'utf8'),
    context
);

const identity = context.HelpCenterCategoryIdentity;
if (!identity) {
    console.error('HelpCenterCategoryIdentity missing');
    process.exit(1);
}

function titles(rows) {
    return (rows || []).map(function (row) { return String(row.title || ''); });
}

const helpCenter = titles(identity.tutorialsForCategory(healthcareId, categories));
const chat = titles(identity.tutorialsForChatTopic({
    id: 'practitioners',
    label: 'Practitioners',
    hc: { categorySlugs: ['healthcare-practitioners'] }
}));
const builtin = titles(identity.tutorialsForSlug('healthcare-practitioners'));
const unrelated = unrelatedId ? titles(identity.tutorialsForCategory(unrelatedId, categories) || []) : [];
const resolvedId = identity.categoryIdBySlug(categories, 'healthcare-practitioners');

const result = {
    resolvedId: resolvedId == null ? null : String(resolvedId),
    helpCenter: helpCenter,
    builtin: builtin,
    chat: chat,
    unrelated: unrelated,
    numericBuiltinHasPractitioner: Array.isArray(context.HELP_CENTER_BUILTIN && context.HELP_CENTER_BUILTIN[15])
        && titles(context.HELP_CENTER_BUILTIN[15]).some(function (title) { return /practitioner/i.test(title); })
};

process.stdout.write(JSON.stringify(result));
