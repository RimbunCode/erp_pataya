import { BubbleMenu } from "@tiptap/react/menus";
import {
  EditorContent,
  ReactRenderer,
  posToDOMRect,
  useEditor,
} from "@tiptap/react";
import { computePosition, flip, shift } from "@floating-ui/dom";
import {
  AlignCenter,
  AlignJustify,
  AlignLeft,
  AlignRight,
  Bold,
  Code,
  Heading1,
  Heading2,
  Heading3,
  ImageIcon,
  Italic,
  Link as LinkIcon,
  List,
  ListOrdered,
  Quote,
  Redo,
  RemoveFormatting,
  Strikethrough,
  Underline as UnderlineIcon,
  Undo,
} from "lucide-react";
import React, {
  forwardRef,
  useEffect,
  useImperativeHandle,
  useRef,
} from "react";

import Image from "@tiptap/extension-image";
import Link from "@tiptap/extension-link";
import Mention from "@tiptap/extension-mention";
import StarterKit from "@tiptap/starter-kit";
import { Plugin } from "@tiptap/pm/state";
import { foreignImageCount, htmlHasForeignImage } from "@/lib/imageSource";
import TextAlign from "@tiptap/extension-text-align";
import TiptapMentionList from "./TiptapMentionList";
import Underline from "@tiptap/extension-underline";
import { cn } from "@/lib/utils";
import { gooeyToast as toast } from "@/lib/gooeyToast";
import { useLaravelReactI18n } from "laravel-react-i18n";

function ToolbarButton({ onClick, active, disabled, title, children }) {
  return (
    <button
      type="button"
      onMouseDown={(e) => {
        e.preventDefault();
        onClick?.();
      }}
      disabled={disabled}
      title={title}
      className={cn(
        "p-1.5 rounded transition-colors",
        active
          ? "bg-primary text-primary-foreground"
          : "hover:bg-accent text-foreground disabled:opacity-30",
      )}
    >
      {children}
    </button>
  );
}

function ToolbarDivider() {
  return <div className="w-px h-5 bg-border mx-0.5 shrink-0" />;
}

function MenuBar({
  editor,
  imageUploadUrl,
  handleImageUpload,
  fileInputRef,
  minimal,
}) {
  if (!editor) return null;

  const setLink = () => {
    const prev = editor.getAttributes("link").href;
    const url = window.prompt("URL", prev ?? "https://");
    if (url === null) return;
    if (url === "") {
      editor.chain().focus().extendMarkRange("link").unsetLink().run();
      return;
    }
    editor.chain().focus().extendMarkRange("link").setLink({ href: url }).run();
  };

  // desk-dashboard-builder: toolbar minimal (mark-level saja) untuk konteks
  // seperti label section — TIDAK menampilkan tombol heading/list/blockquote/
  // align/image karena extension node-level itu sengaja tidak diaktifkan
  // (lihat prop `extensions` di TiptapEditor), tombolnya akan no-op kalau
  // tetap ditampilkan.
  if (minimal) {
    return (
      <div className="flex flex-wrap items-center gap-0.5 p-1.5 border-b border-border bg-muted/50">
        <ToolbarButton
          onClick={() => editor.chain().focus().toggleBold().run()}
          active={editor.isActive("bold")}
          title="Bold"
        >
          <Bold className="size-3.5" />
        </ToolbarButton>
        <ToolbarButton
          onClick={() => editor.chain().focus().toggleItalic().run()}
          active={editor.isActive("italic")}
          title="Italic"
        >
          <Italic className="size-3.5" />
        </ToolbarButton>
        <ToolbarButton
          onClick={() => editor.chain().focus().toggleUnderline().run()}
          active={editor.isActive("underline")}
          title="Underline"
        >
          <UnderlineIcon className="size-3.5" />
        </ToolbarButton>
        <ToolbarButton
          onClick={() => editor.chain().focus().toggleStrike().run()}
          active={editor.isActive("strike")}
          title="Strikethrough"
        >
          <Strikethrough className="size-3.5" />
        </ToolbarButton>
      </div>
    );
  }

  return (
    <div className="flex flex-wrap items-center gap-0.5 p-1.5 border-b border-border bg-muted/50">
      {/* Undo / Redo */}
      <ToolbarButton
        onClick={() => editor.chain().focus().undo().run()}
        disabled={!editor.can().undo()}
        title="Undo"
      >
        <Undo className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().redo().run()}
        disabled={!editor.can().redo()}
        title="Redo"
      >
        <Redo className="size-3.5" />
      </ToolbarButton>

      <ToolbarDivider />

      {/* Headings */}
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleHeading({ level: 1 }).run()}
        active={editor.isActive("heading", { level: 1 })}
        title="Heading 1"
      >
        <Heading1 className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleHeading({ level: 2 }).run()}
        active={editor.isActive("heading", { level: 2 })}
        title="Heading 2"
      >
        <Heading2 className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleHeading({ level: 3 }).run()}
        active={editor.isActive("heading", { level: 3 })}
        title="Heading 3"
      >
        <Heading3 className="size-3.5" />
      </ToolbarButton>

      <ToolbarDivider />

      {/* Marks */}
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleBold().run()}
        active={editor.isActive("bold")}
        title="Bold"
      >
        <Bold className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleItalic().run()}
        active={editor.isActive("italic")}
        title="Italic"
      >
        <Italic className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleUnderline().run()}
        active={editor.isActive("underline")}
        title="Underline"
      >
        <UnderlineIcon className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleStrike().run()}
        active={editor.isActive("strike")}
        title="Strikethrough"
      >
        <Strikethrough className="size-3.5" />
      </ToolbarButton>

      <ToolbarDivider />

      {/* Block elements */}
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleBlockquote().run()}
        active={editor.isActive("blockquote")}
        title="Blockquote"
      >
        <Quote className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleCodeBlock().run()}
        active={editor.isActive("codeBlock")}
        title="Code Block"
      >
        <Code className="size-3.5" />
      </ToolbarButton>

      <ToolbarDivider />

      {/* Lists */}
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleOrderedList().run()}
        active={editor.isActive("orderedList")}
        title="Ordered List"
      >
        <ListOrdered className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().toggleBulletList().run()}
        active={editor.isActive("bulletList")}
        title="Bullet List"
      >
        <List className="size-3.5" />
      </ToolbarButton>

      <ToolbarDivider />

      {/* Text Align */}
      <ToolbarButton
        onClick={() => editor.chain().focus().setTextAlign("left").run()}
        active={editor.isActive({ textAlign: "left" })}
        title="Align Left"
      >
        <AlignLeft className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().setTextAlign("center").run()}
        active={editor.isActive({ textAlign: "center" })}
        title="Align Center"
      >
        <AlignCenter className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().setTextAlign("right").run()}
        active={editor.isActive({ textAlign: "right" })}
        title="Align Right"
      >
        <AlignRight className="size-3.5" />
      </ToolbarButton>
      <ToolbarButton
        onClick={() => editor.chain().focus().setTextAlign("justify").run()}
        active={editor.isActive({ textAlign: "justify" })}
        title="Justify"
      >
        <AlignJustify className="size-3.5" />
      </ToolbarButton>

      <ToolbarDivider />

      {/* Link */}
      <ToolbarButton
        onClick={setLink}
        active={editor.isActive("link")}
        title="Link"
      >
        <LinkIcon className="size-3.5" />
      </ToolbarButton>

      <ToolbarDivider />

      {/* Clear formatting */}
      <ToolbarButton
        onClick={() =>
          editor.chain().focus().unsetAllMarks().clearNodes().run()
        }
        title="Clear Formatting"
      >
        <RemoveFormatting className="size-3.5" />
      </ToolbarButton>

      {/* Image Upload */}
      {imageUploadUrl && (
        <>
          <input
            ref={fileInputRef}
            type="file"
            accept="image/*"
            className="hidden"
            onChange={(e) => {
              const file = e.target.files?.[0];
              if (file) handleImageUpload(file);
              e.target.value = "";
            }}
          />
          <ToolbarDivider />
          <ToolbarButton
            onClick={() => fileInputRef.current?.click()}
            title="Insert Image"
          >
            <ImageIcon size={14} />
          </ToolbarButton>
        </>
      )}
    </div>
  );
}

// Positions the suggestion popup at the caret using Floating UI.
// Mirrors Tiptap's official React mention example.
function updateMentionPosition(editor, element) {
  const virtualElement = {
    getBoundingClientRect: () =>
      posToDOMRect(
        editor.view,
        editor.state.selection.from,
        editor.state.selection.to,
      ),
  };

  computePosition(virtualElement, element, {
    placement: "bottom-start",
    strategy: "absolute",
    middleware: [shift(), flip()],
  }).then(({ x, y, strategy }) => {
    element.style.width = "max-content";
    element.style.position = strategy;
    element.style.left = `${x}px`;
    element.style.top = `${y}px`;
  });
}

// Dot-path id ("doc.customer.name") -> Blade-style arrow accessor ("$doc->customer->name").
export function dotPathToMergeTagToken(id) {
  return `{{ $${id.split(".").join("->")} }}`;
}

// Tiptap kadang menghasilkan/menerima text node dengan `text: null` (mis. saat
// mention node disisipkan di posisi akhir dokumen) — node ini valid untuk
// di-serialize ke JSON tapi invalid untuk schema ProseMirror saat dibaca ulang
// (field `text` wajib string), membuat setContent() gagal parse & dokumen
// tampil kosong. Bersihkan node semacam ini dari tree sebelum disimpan/dibaca.
export function sanitizeProseMirrorJSON(node) {
  if (!node || typeof node !== "object") return node;
  if (Array.isArray(node.content)) {
    node.content = node.content
      .map(sanitizeProseMirrorJSON)
      .filter((child) => !(child.type === "text" && !child.text));
  }
  return node;
}

function escapeHtml(str) {
  return str
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#39;");
}

/**
 * Menormalisasi input content untuk TiptapEditor:
 * - Objek ProseMirror JSON disanitasi dengan `sanitizeProseMirrorJSON`.
 * - String HTML (diawali tag `<...>`) dikembalikan apa adanya.
 * - String plain text (termasuk multiline `\n`) dikonversi menjadi `<p>...</p>`
 *   per baris agar baris baru tidak melebur saat diparse ProseMirror.
 * @param {object | string | null | undefined} value
 * @returns {object | string}
 */
export function normalizeTiptapContent(value) {
  if (value == null || value === "") return "";
  if (typeof value === "object") {
    return sanitizeProseMirrorJSON(value);
  }
  if (typeof value === "string") {
    if (/^\s*<[a-z][\s\S]*>/i.test(value)) {
      return value;
    }
    return value
      .split(/\r?\n/)
      .map((line) => `<p>${escapeHtml(line)}</p>`)
      .join("");
  }
  return "";
}

function buildMentionSuggestion(mentionSourceRef) {
  return {
    char: "@",
    allowedPrefixes: [" "],
    items: async ({ query }) => {
      const fn = mentionSourceRef.current;
      if (!fn) return [];
      try {
        return await fn(query);
      } catch {
        return [];
      }
    },
    render: () => {
      let component;

      return {
        onStart: (props) => {
          component = new ReactRenderer(TiptapMentionList, {
            props,
            editor: props.editor,
          });

          if (!props.clientRect) {
            return;
          }

          component.element.style.position = "absolute";
          component.element.style.zIndex = "100";

          document.body.appendChild(component.element);

          updateMentionPosition(props.editor, component.element);
        },
        onUpdate(props) {
          component.updateProps(props);

          if (!props.clientRect) {
            return;
          }

          updateMentionPosition(props.editor, component.element);
        },
        onKeyDown(props) {
          if (props.event.key === "Escape") {
            component.destroy();
            return true;
          }

          return component.ref?.onKeyDown(props) ?? false;
        },
        onExit() {
          component.element.remove();
          component.destroy();
        },
      };
    },
  };
}

const TiptapEditor = forwardRef(function TiptapEditor(
  {
    value,
    onValueChange,
    onBlur,
    placeholder,
    className,
    mentionSource,
    mentionRenderMode = "label",
    scrollable,
    imageUploadUrl,
    readOnly = false,
    disabled = false,
    // desk-dashboard-builder: variant minimal (mark-level saja: Bold/
    // Italic/Underline/Strike, TANPA Heading/List/Blockquote/Image/
    // TextAlign/Link/Mention) untuk konteks label satu-baris seperti
    // section label — TIDAK mengubah default (variant="full") sehingga
    // Comments.jsx/EmailTemplate/Form.jsx dst tidak terpengaruh sama
    // sekali.
    variant = "full",
  },
  ref,
) {
  const minimal = variant === "minimal";
  const isReadOnly = Boolean(readOnly || disabled);
  const { t } = useLaravelReactI18n();
  const isUpdatingRef = useRef(false);
  const fileInputRef = useRef(null);
  // Keep mentionSource in a ref so buildMentionSuggestion can read latest value
  // without needing to recreate the extension on every render.
  const mentionSourceRef = useRef(mentionSource);
  useEffect(() => {
    mentionSourceRef.current = mentionSource;
  }, [mentionSource]);

  const rejectImageRef = useRef(null);
  rejectImageRef.current = () => {
    toast.error(t("core.upload_file.external_image"));
    return true;
  };
  // Menolak tempel/jatuhkan yang membawa gambar luar (termasuk `data:`, yang kalau tidak hilang diam-diam).
  const rejectForeignTransfer = (transfer) =>
    htmlHasForeignImage(transfer?.getData("text/html")) &&
    rejectImageRef.current();

  const editor = useEditor({
    editable: !isReadOnly,
    extensions: minimal
      ? [
          // Mark-level saja — StarterKit dilewati (bawa node Heading/List/
          // Blockquote/CodeBlock/dst yang tidak diinginkan untuk label
          // satu-baris). Document/Paragraph/Text minimal wajib ada supaya
          // ProseMirror schema valid; StarterKit.configure menonaktifkan
          // node yang tidak dipakai alih-alih exclude manual satu-satu.
          StarterKit.configure({
            heading: false,
            bulletList: false,
            orderedList: false,
            listItem: false,
            blockquote: false,
            codeBlock: false,
            horizontalRule: false,
            code: false,
          }),
          Underline,
        ]
      : [
          StarterKit,
          Underline,
          Image.configure({ inline: false, allowBase64: false }).extend({
            // Jalur lain (sisip, aturan ketik `![](url)`): transaksi yang menambah gambar luar dibatalkan.
            // Isi yang dimuat dari server tidak disaring di sini supaya tidak hilang dari editor.
            addProseMirrorPlugins() {
              return [
                new Plugin({
                  filterTransaction: (tr, state) =>
                    !tr.docChanged ||
                    isUpdatingRef.current ||
                    foreignImageCount(tr.doc) <= foreignImageCount(state.doc) ||
                    !rejectImageRef.current(),
                }),
              ];
            },
          }),
          TextAlign.configure({
            types: ["heading", "paragraph"],
            alignments: ["left", "center", "right", "justify"],
          }),
          Link.configure({
            openOnClick: false,
            HTMLAttributes: {
              rel: "noopener noreferrer",
              target: "_blank",
              class: "tiptap-link",
            },
          }),
          ...(mentionSource
            ? [
                Mention.configure({
                  HTMLAttributes: { class: "mention" },
                  suggestion: buildMentionSuggestion(mentionSourceRef),
                  renderHTML({ options, node }) {
                    if (mentionRenderMode === "mergeTag") {
                      return [
                        "span",
                        {
                          "data-type": "mention",
                          "data-merge-tag": node.attrs.id,
                        },
                        dotPathToMergeTagToken(node.attrs.id),
                      ];
                    }

                    return [
                      "span",
                      {
                        "data-type": "mention",
                        "data-id": node.attrs.id,
                        class: "mention",
                      },
                      `${options.suggestion.char}${node.attrs.label ?? node.attrs.id}`,
                    ];
                  },
                }),
              ]
            : []),
        ],
    content: normalizeTiptapContent(value),
    editorProps: {
      attributes: {
        class: "outline-none min-h-[100px] p-3",
        ...(placeholder ? { "data-placeholder": placeholder } : {}),
      },
      handlePaste: (_view, event) => rejectForeignTransfer(event.clipboardData),
      handleDrop: (_view, event) => rejectForeignTransfer(event.dataTransfer),
    },
    onUpdate({ editor }) {
      if (isUpdatingRef.current) return;
      onValueChange?.(
        sanitizeProseMirrorJSON(editor.getJSON()),
        editor.isEmpty ? "" : editor.getHTML(),
      );
    },
  });

  useEffect(() => {
    if (!editor || editor.isDestroyed) return;
    // `false`: tanpa event update, supaya form tidak dianggap berubah saat dimuat.
    editor.setEditable(!isReadOnly, false);
  }, [isReadOnly, editor]);

  const handleImageUpload = async (file) => {
    if (!imageUploadUrl || !file) return;
    const formData = new FormData();
    formData.append("files[0]", file);
    formData.append("name[0]", file.name);
    formData.append("isPublic[0]", "false");
    try {
      const csrfToken =
        document.querySelector('meta[name="csrf-token"]')?.content ?? "";
      const res = await fetch(imageUploadUrl, {
        method: "POST",
        headers: { "X-CSRF-TOKEN": csrfToken, Accept: "application/json" },
        body: formData,
      });
      const json = await res.json();
      if (json.url) {
        editor.chain().focus().setImage({ src: json.url }).run();
        toast.success(t("core.upload_file.image_upload_success"));
      } else {
        // Pesan validasi server (tipe, ukuran) ditampilkan apa adanya; galat lain memakai pesan umum.
        toast.error(
          res.status === 422 && json.message
            ? json.message
            : t("core.upload_file.image_upload_error"),
        );
      }
    } catch (e) {
      console.error("Image upload failed", e);
      toast.error(t("core.upload_file.image_upload_error"));
    }
  };

  // Sync controlled value → editor content
  useEffect(() => {
    if (!editor || editor.isDestroyed) return;
    if (typeof value === "object" && value !== null) {
      const currentJson = JSON.stringify(editor.getJSON());
      const incomingJson = JSON.stringify(value);
      if (currentJson === incomingJson) return;
    } else {
      const normalized = normalizeTiptapContent(value);
      if (normalized === "" && editor.isEmpty) return;
      if (normalized === editor.getHTML()) return;
    }
    isUpdatingRef.current = true;
    try {
      editor.commands.setContent(normalizeTiptapContent(value), false);
    } catch (e) {
      console.error(
        "TiptapEditor: gagal memuat content, kemungkinan data tersimpan tidak valid",
        e,
      );
    } finally {
      isUpdatingRef.current = false;
    }
  }, [value, editor]);

  useImperativeHandle(ref, () => ({
    getHTML: () => editor?.getHTML() ?? "",
    getJSON: () => editor?.getJSON() ?? {},
    isEmpty: editor?.isEmpty ?? true,
    focus: () => editor?.commands.focus(),
    clearContent: () => editor?.commands.clearContent(true),
  }));

  return (
    <div
      data-testid="tiptap-editor"
      onBlur={(e) => {
        if (!e.currentTarget.contains(e.relatedTarget)) {
          onBlur?.(e);
        }
      }}
      className={cn(
        "border border-input rounded-lg bg-background overflow-hidden",
        scrollable && "flex flex-col",
        className,
      )}
    >
      {!isReadOnly && (
        <MenuBar
          editor={editor}
          imageUploadUrl={minimal ? undefined : imageUploadUrl}
          handleImageUpload={handleImageUpload}
          fileInputRef={fileInputRef}
          minimal={minimal}
        />
      )}
      <EditorContent
        editor={editor}
        className={scrollable ? "flex-1 min-h-0 overflow-y-auto" : undefined}
      />
      {editor && !minimal && !isReadOnly && (
        <BubbleMenu
          editor={editor}
          tippyOptions={{ duration: 100 }}
          className="flex items-center gap-0.5 bg-popover border border-border rounded-md shadow-md p-1"
        >
          <ToolbarButton
            onClick={() => editor.chain().focus().toggleBold().run()}
            active={editor.isActive("bold")}
            title="Bold"
          >
            <Bold className="size-3.5" />
          </ToolbarButton>
          <ToolbarButton
            onClick={() => editor.chain().focus().toggleItalic().run()}
            active={editor.isActive("italic")}
            title="Italic"
          >
            <Italic className="size-3.5" />
          </ToolbarButton>
          <ToolbarButton
            onClick={() => editor.chain().focus().toggleUnderline().run()}
            active={editor.isActive("underline")}
            title="Underline"
          >
            <UnderlineIcon className="size-3.5" />
          </ToolbarButton>
          <ToolbarButton
            onClick={() => editor.chain().focus().toggleStrike().run()}
            active={editor.isActive("strike")}
            title="Strike"
          >
            <Strikethrough className="size-3.5" />
          </ToolbarButton>
          <ToolbarDivider />
          <ToolbarButton
            onClick={() => {
              const prev = editor.getAttributes("link").href;
              const url = window.prompt("URL", prev ?? "https://");
              if (url === null) return;
              if (url === "") {
                editor
                  .chain()
                  .focus()
                  .extendMarkRange("link")
                  .unsetLink()
                  .run();
                return;
              }
              editor
                .chain()
                .focus()
                .extendMarkRange("link")
                .setLink({ href: url })
                .run();
            }}
            active={editor.isActive("link")}
            title="Link"
          >
            <LinkIcon className="size-3.5" />
          </ToolbarButton>
        </BubbleMenu>
      )}
    </div>
  );
});

export default TiptapEditor;
