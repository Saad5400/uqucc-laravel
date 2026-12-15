// @vitest-environment jsdom
import { Editor } from '@tiptap/core';
import { afterEach, describe, expect, it } from 'vitest';

import { buildEditorExtensions, editorDocToHtml } from '@/components/manage/editor/extensions';

const messageExtensions = buildEditorExtensions('message');

let editor: Editor | null = null;

function makeEditor(content: string): Editor {
    editor = new Editor({ extensions: buildEditorExtensions('message'), content });

    return editor;
}

afterEach(() => {
    editor?.destroy();
    editor = null;
});

describe('codeBlock commands', () => {
    it('turns the current paragraph into a code block', () => {
        const activeEditor = makeEditor('<p>const a = 1;</p>');

        expect(activeEditor.chain().focus('end').toggleCodeBlock().run()).toBe(true);
        expect(activeEditor.isActive('codeBlock')).toBe(true);
        expect(editorDocToHtml(activeEditor.getJSON(), messageExtensions)).toBe('<pre><code>const a = 1;</code></pre>');
    });

    it('starts an empty code block from an empty paragraph', () => {
        const activeEditor = makeEditor('<p></p>');

        expect(activeEditor.chain().focus().toggleCodeBlock().run()).toBe(true);
        expect(activeEditor.isActive('codeBlock')).toBe(true);
    });

    it('turns a code block back into a paragraph on a second toggle', () => {
        const activeEditor = makeEditor('<pre><code>echo 1;</code></pre>');

        expect(activeEditor.chain().focus('end').toggleCodeBlock().run()).toBe(true);
        expect(activeEditor.isActive('codeBlock')).toBe(false);
        expect(editorDocToHtml(activeEditor.getJSON(), messageExtensions)).toBe('<p>echo 1;</p>');
    });

    it('keeps a line break inside the block instead of splitting it', () => {
        const activeEditor = makeEditor('<pre><code>a</code></pre>');

        activeEditor.chain().focus('end').run();
        activeEditor.view.someProp('handleKeyDown', (handler) => handler(activeEditor.view, new KeyboardEvent('keydown', { key: 'Enter' })));
        activeEditor.commands.insertContent('b');

        expect(activeEditor.getJSON().content).toHaveLength(1);
        expect(editorDocToHtml(activeEditor.getJSON(), messageExtensions)).toBe('<pre><code>a\nb</code></pre>');
    });
});
