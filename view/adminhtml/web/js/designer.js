define(['mage/translate'], function ($t) {
    'use strict';

    var types = {
        field: $t('Event field'),
        literal: $t('Fixed value'),
        text: $t('Text with fields'),
        object: $t('Object'),
        array: $t('Array'),
        each: $t('Repeat for each item')
    };

    function el(tag, className, text) {
        var element = document.createElement(tag);
        element.className = className || '';
        if (text !== undefined) {
            element.textContent = text;
        }
        return element;
    }

    function button(text, action, className, disabled) {
        var control = el('button', className || 'action-secondary', text);
        control.type = 'button';
        control.disabled = Boolean(disabled);
        control.addEventListener('click', action);
        return control;
    }

    function labelled(text, control) {
        var label = el('label', 'kk-webhooks-field');
        label.append(el('span', 'kk-webhooks-field-label', text), control);
        return label;
    }

    function options(control, choices, value, placeholder) {
        control.replaceChildren();
        if (placeholder) {
            control.add(new Option(placeholder, ''));
        }
        Object.keys(choices).forEach(function (key) {
            control.add(new Option(choices[key], key));
        });
        if (value && !Object.prototype.hasOwnProperty.call(choices, value)) {
            control.add(new Option(value + ' (' + $t('Unavailable') + ')', value));
        }
        control.value = value || '';
    }

    function select(text, choices, value, change, placeholder) {
        var control = el('select', 'admin__control-select');
        options(control, choices, value, placeholder);
        control.addEventListener('change', function () {
            change(control.value);
        });
        return labelled(text, control);
    }

    function textInput(text, value, change, settings) {
        settings = settings || {};
        var control = el(settings.multiline ? 'textarea' : 'input', settings.multiline ? 'admin__control-textarea' : 'admin__control-text');
        control.value = value === null || value === undefined ? '' : value;
        if (!settings.multiline) {
            control.type = settings.type || 'text';
        }
        if (settings.type === 'number') {
            control.step = 'any';
        }
        if (settings.maximum) {
            control.maxLength = settings.maximum;
        }
        if (settings.required) {
            control.required = true;
        }
        control.addEventListener('input', function () {
            change(control.value);
        });
        return labelled(text, control);
    }

    function previewResult(item) {
        var card = el('article', 'kk-designer-result');
        var heading = item.name || $t('Current draft');
        var reason = item.reason;
        if (reason === 'matched') {
            reason = $t('Matched');
        } else if (reason === 'conditions') {
            reason = $t('Conditions did not match');
        }
        card.append(el('h3', '', heading));
        if (item.host) {
            card.append(el('p', 'kk-webhooks-hint kk-webhooks-break', item.host));
        }
        var badges = el('div', 'kk-designer-badges');
        badges.append(
            el('span', 'kk-webhooks-badge', item.enabled ? $t('Enabled') : $t('Paused')),
            el('span', item.matched ? 'kk-webhooks-badge kk-webhooks-status-delivered' : 'kk-webhooks-badge', reason)
        );
        card.append(badges);
        if (item.checks && item.checks.length) {
            var checks = el('details', 'kk-designer-json');
            checks.open = !item.matched;
            checks.append(el('summary', '', $t('Condition results')));
            var list = el('ul', '');
            item.checks.forEach(function (check) {
                var result = check.matched ? $t('Matched') : $t('Did not match');
                var operation = check.operation === 'all' ? $t('AND') : $t('OR');
                if (check.field) {
                    operation = check.field + ' · ' + check.operation;
                }
                if (!check.available) {
                    result = $t('Field unavailable for this event');
                }
                list.append(el('li', '', check.position + ' · ' + operation + ' · ' + result));
            });
            checks.append(list);
            card.append(checks);
        }
        if (item.payload !== null && item.payload !== undefined && !Array.isArray(item.payload)) {
            var details = el('details', 'kk-designer-json');
            details.open = item.matched || !item.name;
            details.append(el('summary', '', $t('JSON payload')), el('pre', '', JSON.stringify(item.payload, null, 2)));
            card.append(details);
        }
        return card;
    }

    function Preview(root, url, trigger) {
        var results = root.querySelector('[data-kk-results]');
        var status = root.querySelector('[data-kk-status]');
        var revision = 0;

        this.invalidate = function () {
            revision++;
            if (results.childElementCount || status.textContent) {
                results.replaceChildren();
                status.textContent = $t('Preview inputs changed. Run the preview again.');
            }
        };

        this.run = function (body) {
            var requested = ++revision;
            results.replaceChildren();
            status.textContent = $t('Preparing preview…');
            trigger.disabled = true;
            return fetch(url, {
                method: 'POST',
                body: body,
                headers: {'Accept': 'application/json'},
                credentials: 'same-origin',
                cache: 'no-store'
            }).then(function (response) {
                return response.json();
            }).then(function (response) {
                if (requested !== revision) {
                    return;
                }
                if (response.error) {
                    status.textContent = response.message || $t('Webhook preview is unavailable.');
                    return;
                }
                if (!Array.isArray(response.items)) {
                    throw new Error('Invalid preview response');
                }
                response.items.forEach(function (item) {
                    results.append(previewResult(item));
                });
                status.textContent = response.items.length ?
                    $t('Preview ready.') : $t('Create an endpoint to see simulation results.');
            }).catch(function () {
                if (requested === revision) {
                    status.textContent = $t('Webhook preview is unavailable. Refresh the page and try again.');
                }
            }).finally(function () {
                trigger.disabled = false;
            });
        };
    }

    function simulator(config, root) {
        var form = root.querySelector('[data-kk-simulator]');
        var source = root.querySelector('[data-kk-source]');
        var order = root.querySelector('[data-kk-order]');
        var trigger = root.querySelector('[data-kk-run]');
        var preview = new Preview(root, config.previewUrl, trigger);

        function updateMode() {
            if (!source) {
                return;
            }
            var existing = source.value === 'order';
            order.hidden = !existing;
            order.querySelector('input').required = existing;
            order.querySelector('input').disabled = !existing;
            root.querySelectorAll('[data-kk-sample-field]').forEach(function (field) {
                field.hidden = existing;
                field.querySelector('select').disabled = existing;
            });
        }

        updateMode();
        trigger.disabled = false;
        form.addEventListener('change', function () {
            updateMode();
            preview.invalidate();
        });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (!trigger.disabled) {
                preview.run(new URLSearchParams(new FormData(form)));
            }
        });
    }

    function Editor(config, root) {
        this.config = config;
        this.root = root;
        this.form = root.closest('form');
        this.input = root.querySelector('[name="design_json"]');
        var saved = JSON.parse(this.input.value);
        this.design = Array.isArray(saved) ? {} : saved;
        this.design.privacy = this.design.privacy || {};
        this.previewButton = root.querySelector('[data-kk-preview]');
        this.sampleTopic = root.querySelector('[data-kk-topic]');
        this.preview = new Preview(root, config.previewUrl, this.previewButton);
        this.start();
    }

    Editor.prototype.topicInputs = function () {
        return Array.from(this.form.querySelectorAll('[name="topics[]"]'));
    };

    Editor.prototype.topics = function () {
        return this.topicInputs().filter(function (control) {
            return control.checked;
        }).map(function (control) {
            return control.value;
        });
    };

    Editor.prototype.fields = function () {
        var result = {};
        this.topics().forEach(function (topic) {
            Object.entries(this.config.topics[topic] || {}).forEach(function (entry) {
                var path = entry[0];
                var type = entry[1];
                var available = result[path];
                if (available && available.type !== type) {
                    available.type = 'text';
                } else {
                    result[path] = Object.assign({}, this.config.fields[path], {type: type});
                }
            }, this);
        }, this);
        return result;
    };

    Editor.prototype.fieldChoices = function (purpose, scope) {
        var choices = {};
        var fields = this.fields();
        Object.keys(fields).sort(function (left, right) {
            return fields[left].label.localeCompare(fields[right].label) || left.localeCompare(right);
        }).forEach(function (path) {
            var field = fields[path];
            var collection = field.type === 'collection';
            if ((purpose === 'rules' && (field.private || collection)) ||
                (purpose === 'collection' && !collection) ||
                (purpose === 'privacy' && path.indexOf('data.') !== 0) ||
                (purpose === 'mapping' && collection) ||
                (purpose === 'text' && (collection || field.type === 'numbers' || field.type === 'strings'))) {
                return;
            }
            if ((purpose === 'mapping' || purpose === 'text') &&
                path.indexOf('.*.') !== -1 && (!scope || path.indexOf(scope + '.*.') !== 0)) {
                return;
            }
            choices[path] = field.label + ' · ' + path + (field.private ? ' (' + $t('masked by default') + ')' : '');
        });
        return choices;
    };

    Editor.prototype.update = function () {
        this.input.value = JSON.stringify(this.design);
        this.preview.invalidate();
    };

    Editor.prototype.start = function () {
        var self = this;
        this.root.querySelector('.kk-designer-panels').hidden = false;
        this.form.addEventListener('change', function (event) {
            if (event.target.name === 'topics[]') {
                self.render();
                self.preview.invalidate();
            } else if (event.target.name === 'store_id' || event.target.name === 'enabled' ||
                event.target.name.indexOf('settings[') === 0) {
                self.preview.invalidate();
            }
        });
        this.sampleTopic.addEventListener('change', function () {
            self.preview.invalidate();
        });
        this.previewButton.addEventListener('click', function () {
            self.previewDraft();
        });
        this.setupRecipes();
        this.render();
    };

    Editor.prototype.setupRecipes = function () {
        var self = this;
        var recipePicker = this.root.querySelector('[data-kk-recipes]');
        var apply = this.root.querySelector('[data-kk-apply]');
        var help = this.root.querySelector('[data-kk-recipe-help]');
        var recipes = this.config.recipes;
        var groups = {
            direct: el('optgroup'),
            workflow: el('optgroup')
        };
        groups.direct.label = $t('Direct webhooks');
        groups.workflow.label = $t('Workflow or relay recipes');
        recipePicker.add(new Option($t('Choose a recipe'), ''));
        Object.entries(recipes).forEach(function (entry) {
            groups[entry[1].kind].append(new Option(entry[1].label, entry[0]));
        });
        recipePicker.append(groups.direct, groups.workflow);
        recipePicker.addEventListener('change', function () {
            var recipe = recipes[recipePicker.value];
            apply.disabled = !recipe;
            help.textContent = recipe ? recipe.help : '';
        });
        apply.addEventListener('click', function () {
            var recipe = recipes[recipePicker.value];
            if (!recipe || (self.design.mapping && !window.confirm($t('Replace the current JSON mapping with this recipe?')))) {
                return;
            }
            self.design.mapping = JSON.parse(JSON.stringify(recipe.mapping));
            self.topicInputs().forEach(function (input) {
                if (input.value === recipe.topic) {
                    input.checked = true;
                }
            });
            self.sampleTopic.value = recipe.topic;
            self.update();
            self.render();
            self.sampleTopic.value = recipe.topic;
        });
    };

    Editor.prototype.render = function () {
        this.renderRules();
        this.renderMapping();
        this.renderPrivacy();
        var labels = {};
        this.topics().forEach(function (topic) {
            labels[topic] = this.config.topicLabels[topic];
        }, this);
        var current = this.sampleTopic.value;
        var keys = Object.keys(labels);
        options(this.sampleTopic, labels, labels[current] ? current : keys[0], keys.length ? '' : $t('Select events above'));
    };

    Editor.prototype.previewDraft = function () {
        var invalid = Array.from(this.root.querySelectorAll('input, textarea, select')).find(function (control) {
            return !control.checkValidity();
        });
        if (invalid) {
            invalid.reportValidity();
            return;
        }
        var topic = this.sampleTopic.value;
        if (!topic) {
            this.root.querySelector('[data-kk-status]').textContent = $t('Select an event subscription to preview.');
            return;
        }
        var body = new URLSearchParams();
        body.set('mode', 'draft');
        body.set('topic', topic);
        body.set('store_id', this.form.querySelector('[name="store_id"]').value);
        body.set('enabled', this.form.querySelector('[name="enabled"]').value);
        body.set('form_key', this.form.querySelector('[name="form_key"]').value);
        body.set('design_json', this.input.value);
        var form = this.form;
        ['website_id', 'stock_id', 'source_code'].forEach(function (key) {
            var field = form.elements.namedItem('settings[' + key + ']');
            if (field) {
                body.set('scope[' + key + ']', field.value);
            }
        });
        this.topics().forEach(function (selected) {
            body.append('topics[]', selected);
        });
        this.preview.run(body);
    };

    Editor.prototype.rule = function () {
        return {type: 'condition', field: '', operator: 'eq', value: ''};
    };

    Editor.prototype.renderRules = function () {
        var self = this;
        var panel = this.root.querySelector('[data-kk-rules]');
        panel.replaceChildren();
        if (!this.design.rules) {
            panel.append(el('p', 'kk-webhooks-hint', $t('Accept all events in the selected subscription.')));
            panel.append(button($t('Add Condition Group'), function () {
                self.design.rules = {type: 'all', children: [self.rule()]};
                self.update();
                self.renderRules();
                panel.querySelector('select').focus();
            }));
            return;
        }
        panel.append(this.ruleElement(this.design.rules, function () {
            delete self.design.rules;
            self.update();
            self.renderRules();
            panel.querySelector('button').focus();
        }));
    };

    Editor.prototype.ruleElement = function (rule, remove) {
        var self = this;
        if (rule.type === 'condition') {
            return this.condition(rule, remove);
        }
        var group = el('div', 'kk-designer-group');
        var header = el('div', 'kk-designer-toolbar');
        header.append(
            select($t('Match'), {all: $t('All conditions (AND)'), any: $t('Any condition (OR)')}, rule.type, function (type) {
                rule.type = type;
                self.update();
            }),
            button($t('Remove Group'), remove, 'action-tertiary')
        );
        group.append(header);
        var children = el('div', 'kk-designer-children');
        rebuildChildren();
        group.append(children);

        var actions = el('div', 'kk-designer-toolbar');
        actions.append(
            button($t('Add Condition'), function () {
                rule.children.push(self.rule());
                self.update();
                rebuildChildren();
                children.lastElementChild.querySelector('select').focus();
            }),
            button($t('Add Nested Group'), function () {
                rule.children.push({type: 'all', children: [self.rule()]});
                self.update();
                rebuildChildren();
                children.lastElementChild.querySelector('select').focus();
            })
        );
        group.append(actions);
        return group;

        function rebuildChildren() {
            children.replaceChildren();
            rule.children.forEach(function (child, index) {
                children.append(self.ruleElement(child, function () {
                    rule.children.splice(index, 1);
                    self.update();
                    rebuildChildren();
                    header.querySelector('select').focus();
                }));
            });
            if (!rule.children.length) {
                children.append(el('p', 'kk-webhooks-hint', $t('Add a condition or remove this group.')));
            }
        }
    };

    Editor.prototype.condition = function (rule, remove) {
        var self = this;
        var row = el('div', 'kk-designer-condition');
        var rowFields = el('div', 'kk-designer-controls');
        populate();
        row.append(rowFields, button($t('Remove Condition'), remove, 'action-tertiary'));
        return row;

        function populate(focus) {
            var field = self.fields()[rule.field];
            var type = field ? field.type : 'text';
            if (type === 'numbers') {
                type = 'number';
            } else if (type === 'strings') {
                type = 'text';
            }
            var operators = {};
            Object.entries(self.config.operators).forEach(function (operator) {
                if (operator[1][1].indexOf(type) !== -1) {
                    operators[operator[0]] = operator[1][0];
                }
            });
            rowFields.replaceChildren(
                select($t('Field'), self.fieldChoices('rules'), rule.field, function (value) {
                    rule.field = value;
                    rule.operator = 'eq';
                    rule.value = '';
                    self.update();
                    populate(0);
                }, $t('Choose an event field')),
                select($t('Operator'), operators, rule.operator, function (value) {
                    rule.operator = value;
                    rule.value = value === 'in' || value === 'not_in' ? [] : '';
                    self.update();
                    populate(1);
                })
            );
            renderOperand(type);
            if (typeof focus === 'number') {
                rowFields.querySelectorAll('select')[focus].focus();
            }
        }

        function renderOperand(type) {
            if (rule.operator === 'exists' || rule.operator === 'missing') {
                return;
            }
            if (rule.operator === 'in' || rule.operator === 'not_in') {
                rowFields.append(textInput($t('Values (one per line)'), (Array.isArray(rule.value) ? rule.value : []).join('\n'), function (value) {
                    rule.value = value.split(/\r?\n/).filter(function (line) { return line !== ''; });
                    self.update();
                }, {multiline: true, required: true, maximum: 12800}));
            } else if (type === 'boolean') {
                rowFields.append(select($t('Value'), {true: $t('True'), false: $t('False')}, String(rule.value), function (value) {
                    rule.value = value;
                    self.update();
                }, $t('Choose a value')));
            } else {
                rowFields.append(textInput($t('Value'), rule.value, function (value) {
                    rule.value = value;
                    self.update();
                }, {maximum: 256}));
            }
        }
    };

    Editor.prototype.newMapping = function (type) {
        switch (type) {
            case 'object':
                return {type: type, entries: []};
            case 'array':
                return {type: type, items: []};
            case 'each':
                return {type: type, field: Object.keys(this.fieldChoices('collection'))[0] || '', item: {type: 'object', entries: []}};
            case 'text':
                return {type: type, parts: [{type: 'literal', value: ''}]};
            case 'field':
                return {type: type, field: ''};
            default:
                return {type: 'literal', value: ''};
        }
    };

    Editor.prototype.renderMapping = function () {
        var self = this;
        var panel = this.root.querySelector('[data-kk-mapping]');
        panel.replaceChildren();
        if (!this.design.mapping) {
            panel.append(button($t('Build Custom Payload'), function () {
                self.design.mapping = self.newMapping('object');
                self.update();
                self.renderMapping();
                panel.querySelector('.kk-designer-children button').focus();
            }));
            return;
        }
        panel.append(button($t('Use Standard Envelope'), function () {
            if (window.confirm($t('Remove the custom mapping and use the standard event envelope?'))) {
                delete self.design.mapping;
                self.update();
                self.renderMapping();
                panel.querySelector('button').focus();
            }
        }, 'action-tertiary'));
        panel.append(this.mapping(this.design.mapping, ''));
    };

    Editor.prototype.mapping = function (node, scope) {
        switch (node.type) {
            case 'object':
                return this.nodeList(node, 'entries', $t('Add JSON Field'), scope);
            case 'array':
                return this.nodeList(node, 'items', $t('Add Array Element'), scope);
            case 'text':
                return this.nodeList(node, 'parts', $t('Add Text Segment'), scope);
            case 'each':
                return this.collection(node);
            case 'field':
                return this.mapField(node, scope, 'mapping');
            default:
                return this.literal(node);
        }
    };

    Editor.prototype.mapField = function (node, scope, purpose) {
        var self = this;
        return select($t('Source field'), this.fieldChoices(purpose, scope), node.field, function (path) {
            node.field = path;
            self.update();
        }, $t('Choose an event field'));
    };

    Editor.prototype.collection = function (node) {
        var self = this;
        var group = el('div', 'kk-designer-group');
        render();
        return group;

        function render(focus) {
            var entry = self.nodeEntry(node.item, node.field, function (newNode) {
                node.item = newNode;
                self.update();
            });
            group.replaceChildren(
                select($t('Source collection'), self.fieldChoices('collection'), node.field, function (path) {
                    node.field = path;
                    self.update();
                    render(true);
                }, $t('Choose a collection')),
                entry
            );
            if (focus) {
                group.querySelector('select').focus();
            }
        }
    };

    Editor.prototype.nodeEntry = function (node, scope, replace, textOnly) {
        var self = this;
        var container = el('div', 'kk-designer-node');
        render();
        return container;

        function render(focus) {
            var choices = textOnly ? {literal: $t('Plain text'), field: $t('Event field')} : Object.assign({}, types);
            if (!Object.keys(self.fieldChoices('collection')).length || scope) {
                delete choices.each;
            }
            container.replaceChildren(select($t('Value type'), choices, node.type, function (type) {
                node = self.newMapping(type);
                replace(node);
                render(true);
            }), textOnly && node.type === 'literal' ?
                textInput($t('Text'), node.value, function (value) {
                    node.value = value;
                    self.update();
                }, {multiline: true, maximum: 2048}) :
                (textOnly ? self.mapField(node, scope, 'text') : self.mapping(node, scope))
            );
            if (focus) {
                container.querySelector('select').focus();
            }
        }
    };

    Editor.prototype.nodeList = function (node, key, caption, scope) {
        var self = this;
        var group = el('div', 'kk-designer-children');
        var items = el('div', 'kk-designer-node-list');
        var values = node[key];
        var add = button(caption, function () {
            var blank = self.newMapping(key === 'entries' ? 'field' : 'literal');
            values.push(key === 'entries' ? {key: '', node: blank} : blank);
            self.update();
            render();
            items.lastElementChild.querySelector('input, select, textarea').focus();
        });
        group.append(items, add);
        render();
        return group;

        function render() {
            items.replaceChildren();
            values.forEach(function (entry, index) {
                var row = el('div', 'kk-designer-group');
                var toolbar = el('div', 'kk-designer-toolbar');
                if (key === 'entries') {
                    toolbar.append(textInput($t('JSON field name'), entry.key, function (value) {
                        entry.key = value;
                        self.update();
                    }, {required: true, maximum: 100}));
                } else {
                    toolbar.append(
                        button($t('Move Up'), function () { move(index, -1); }, 'action-tertiary', index === 0),
                        button($t('Move Down'), function () { move(index, 1); }, 'action-tertiary', index + 1 === values.length)
                    );
                }
                toolbar.append(button($t('Remove'), function () {
                    values.splice(index, 1);
                    self.update();
                    render();
                    add.focus();
                }, 'action-tertiary'));
                row.append(toolbar, self.nodeEntry(key === 'entries' ? entry.node : entry, scope, function (newNode) {
                    if (key === 'entries') {
                        entry.node = newNode;
                    } else {
                        values[index] = newNode;
                    }
                    self.update();
                }, key === 'parts'));
                items.append(row);
            });
        }

        function move(index, amount) {
            var item = values[index];
            values[index] = values[index + amount];
            values[index + amount] = item;
            self.update();
            render();
            items.children[index + amount].querySelector('select').focus();
        }
    };

    Editor.prototype.literal = function (node) {
        var self = this;
        var current = node.value === null ? 'null' : typeof node.value;
        var row = el('div', 'kk-designer-controls');
        render();
        return row;

        function render(focus) {
            row.replaceChildren(select($t('Fixed value type'), {
                string: $t('Text'), number: $t('Number'), boolean: $t('Boolean'), null: $t('Null')
            }, current, function (type) {
                current = type;
                node.value = {number: 0, boolean: false, null: null, string: ''}[type];
                self.update();
                render(true);
            }));
            if (current === 'boolean') {
                row.append(select($t('Value'), {true: $t('True'), false: $t('False')}, String(node.value), function (value) {
                    node.value = value === 'true';
                    self.update();
                }));
            } else if (current !== 'null') {
                row.append(textInput($t('Value'), node.value, function (value) {
                    node.value = current === 'number' ? Number(value) : value;
                    self.update();
                }, {type: current === 'number' ? 'number' : 'text', required: current === 'number', maximum: 2048}));
            }
            if (focus) {
                row.querySelector('select').focus();
            }
        }
    };

    Editor.prototype.renderPrivacy = function () {
        var self = this;
        var panel = this.root.querySelector('[data-kk-privacy]');
        var privacy = this.design.privacy;
        var all = this.fieldChoices('privacy');
        var unassigned = Object.keys(all).filter(function (path) {
            return !privacy[path];
        });
        panel.replaceChildren();
        if (!Object.keys(privacy).length) {
            panel.append(el('p', 'kk-webhooks-hint', $t('Private source fields are masked by default.')));
        }
        Object.entries(privacy).forEach(function (entry) {
            var path = entry[0];
            var row = el('div', 'kk-designer-toolbar');
            var choices = {};
            unassigned.concat([path]).forEach(function (choice) {
                if (all[choice]) {
                    choices[choice] = all[choice];
                }
            });
            row.append(
                select($t('Field'), choices, path, function (value) {
                    privacy[value] = privacy[path];
                    delete privacy[path];
                    self.update();
                    self.renderPrivacy();
                }),
                select($t('Protection'), {mask: $t('Mask'), omit: $t('Omit')}, entry[1], function (value) {
                    privacy[path] = value;
                    self.update();
                }),
                button($t('Remove'), function () {
                    delete privacy[path];
                    self.update();
                    self.renderPrivacy();
                    panel.querySelector('.action-secondary').focus();
                }, 'action-tertiary')
            );
            panel.append(row);
        });
        panel.append(button($t('Add Privacy Rule'), function () {
            privacy[unassigned[0]] = 'mask';
            self.update();
            self.renderPrivacy();
            var controls = panel.querySelectorAll('select');
            controls[controls.length - 2].focus();
        }, 'action-secondary', !unassigned.length));
    };

    return function (config, root) {
        if (config.mode === 'simulator') {
            simulator(config, root);
        } else {
            new Editor(config, root);
        }
    };
});
