// Part of scripts_names_test.py: the names a script uses and nobody has declared, and the functions nobody uses. Node's own parser reads the files.
const fs = require('fs');
const acorn = require('internal/deps/acorn/acorn/dist/acorn');
const files = process.argv.slice(2);
const declared = new Set(), missing = [], functions = [];

function names(pattern, out = []) {
    if (!pattern) return out;
    if (pattern.type === 'Identifier') out.push(pattern.name);
    else if (pattern.type === 'ObjectPattern') pattern.properties.forEach((p) => names(p.value || p.argument, out));
    else if (pattern.type === 'ArrayPattern') pattern.elements.forEach((e) => names(e, out));
    else if (pattern.type === 'AssignmentPattern') names(pattern.left, out);
    else if (pattern.type === 'RestElement') names(pattern.argument, out);
    return out;
}

for (const file of files) {
    const code = fs.readFileSync(file, 'utf8');
    const tree = acorn.parse(code, { ecmaVersion: 'latest', sourceType: 'script', locations: true });
    const isFunction = (n) => /Function/.test(n.type);
    // Every scope first, then every use of a name, looked for from the inside out.
    const uses = [];
    const walk = (node, scopes) => {
        if (!node || typeof node.type !== 'string') return;
        let here = scopes;
        if (isFunction(node)) {
            if (node.type === 'FunctionDeclaration') { scopes[0].names.add(node.id.name); functions.push([node.id.name, file, node.loc.start.line]); }
            here = [{ names: new Set([...(node.id ? [node.id.name] : []), ...node.params.flatMap((p) => names(p)), 'arguments']), fn: true }, ...scopes];
        } else if (['BlockStatement', 'ForStatement', 'ForInStatement', 'ForOfStatement', 'SwitchStatement', 'CatchClause'].includes(node.type)) {
            here = [{ names: new Set(node.type === 'CatchClause' ? names(node.param) : []) }, ...scopes];
        } else if (node.type === 'VariableDeclaration') {
            const into = node.kind === 'var' ? scopes.find((s) => s.fn) : scopes[0];
            node.declarations.forEach((d) => { if (d.init && isFunction(d.init) && d.id.type === 'Identifier') functions.push([d.id.name, file, d.loc.start.line]); });
            node.declarations.forEach((d) => names(d.id).forEach((n) => into.names.add(n)));
        } else if (node.type === 'ClassDeclaration') scopes[0].names.add(node.id.name);
        if (node.type === 'AssignmentExpression' && node.left.type === 'MemberExpression' && node.left.object.name === 'window' && !node.left.computed) declared.add(node.left.property.name);
        if (node.type === 'CallExpression' && node.callee.type === 'MemberExpression' && node.callee.property.name === 'assign' && node.arguments[0]?.name === 'window' && node.arguments[1]?.type === 'ObjectExpression') node.arguments[1].properties.forEach((p) => p.key && declared.add(p.key.name));
        if (node.type === 'Identifier') { uses.push([node, scopes]); return; }
        for (const key of Object.keys(node)) {
            if (key === 'loc' || (key === 'property' || key === 'key') && !node.computed && !(key === 'key' && node.shorthand) || key === 'label') continue;
            const child = node[key];
            (Array.isArray(child) ? child : [child]).forEach((c) => c && typeof c === 'object' && walk(c, here));
        }
    };
    const top = { names: new Set(), fn: true };
    walk(tree, [top]);
    top.names.forEach((n) => declared.add(n));
    const seen = new Set();
    for (const [node, scopes] of uses) if (!scopes.some((s) => s.names.has(node.name)) && !seen.has(node.name)) { seen.add(node.name); missing.push([node.name, file, node.loc.start.line]); }
}
console.log(JSON.stringify({ missing: missing.filter(([name]) => !declared.has(name)), functions }));
