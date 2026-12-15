import { mergeAttributes, Node, textblockTypeInputRule, type CommandProps } from '@tiptap/core';
import { VueNodeViewRenderer } from '@tiptap/vue-3';

import CodeBlockView from '../views/CodeBlockView.vue';

const CodeBlock = Node.create({
    name: 'codeBlock',
    group: 'block',
    content: 'text*',
    marks: '',
    code: true,
    defining: true,

    addOptions() {
        return {
            HTMLAttributes: {},
        };
    },

    addAttributes() {
        return {
            language: {
                default: null,
                parseHTML: (element) => element.getAttribute('data-language') || element.classList[0]?.replace('language-', '') || null,
                renderHTML: (attributes) => {
                    if (!attributes.language) {
                        return {};
                    }
                    return {
                        'data-language': attributes.language,
                        class: `language-${attributes.language}`,
                    };
                },
            },
        };
    },

    parseHTML() {
        return [
            {
                tag: 'pre',
                preserveWhitespace: 'full',
            },
        ];
    },

    renderHTML({ HTMLAttributes }) {
        return ['pre', mergeAttributes(this.options.HTMLAttributes, HTMLAttributes), ['code', {}, 0]];
    },

    addCommands() {
        return {
            setCodeBlock:
                (attributes?: { language: string }) =>
                ({ commands }: CommandProps) => {
                    return commands.setNode(this.name, attributes);
                },
            toggleCodeBlock:
                (attributes?: { language: string }) =>
                ({ commands }: CommandProps) => {
                    return commands.toggleNode(this.name, 'paragraph', attributes);
                },
            unsetCodeBlock:
                () =>
                ({ commands }: CommandProps) => {
                    return commands.setNode('paragraph');
                },
        };
    },

    addKeyboardShortcuts() {
        return {
            'Mod-Alt-c': () => this.editor.commands.toggleCodeBlock(),

            /** Backspace in an empty block at the top of the document turns it back into a paragraph. */
            Backspace: () => {
                const { empty, $anchor } = this.editor.state.selection;
                const isAtStart = $anchor.pos === 1;

                if (!empty || $anchor.parent.type.name !== this.name) {
                    return false;
                }

                if (isAtStart || !$anchor.parent.textContent.length) {
                    return this.editor.commands.clearNodes();
                }

                return false;
            },

            /** Enter twice on a trailing empty line leaves the block for a new paragraph under it. */
            Enter: ({ editor }) => {
                const { state } = editor;
                const { selection } = state;
                const { $from, empty } = selection;

                if (!empty || $from.parent.type !== this.type) {
                    return false;
                }

                const isAtEnd = $from.parentOffset === $from.parent.nodeSize - 2;
                const endsWithDoubleNewline = $from.parent.textContent.endsWith('\n\n');

                if (!isAtEnd || !endsWithDoubleNewline) {
                    return false;
                }

                return editor
                    .chain()
                    .command(({ tr }) => {
                        tr.delete($from.pos - 2, $from.pos);

                        return true;
                    })
                    .exitCode()
                    .run();
            },
        };
    },

    addInputRules() {
        return [
            textblockTypeInputRule({
                find: /^```([a-z]+)?[\s\n]$/,
                type: this.type,
                getAttributes: (match) => ({ language: match[1] ?? null }),
            }),
        ];
    },

    addNodeView() {
        return VueNodeViewRenderer(CodeBlockView);
    },
});

export default CodeBlock;
