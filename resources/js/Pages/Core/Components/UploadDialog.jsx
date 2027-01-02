import { staleTabMessage } from "@/lib/branchHeader";
import {
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/Components/ui/dialog";
import { Laptop2, LibraryIcon } from "lucide-react";
import React, { useCallback, useId, useRef, useState } from "react";
import { cn, formatBytes, generateRandom } from "@/lib/utils";

import { Button } from "@/Components/ui/button";
import FileItem from "./FileItem";
import LoadingIcon from "@/Components/LoadingIcon";
import Library from "@/Pages/Core/Components/Library/Library";
import { Progress } from "@/Components/ui/progress";
import { Transition } from "@headlessui/react";
import axios from "axios";
import { router, usePage } from "@inertiajs/react";
import { gooeyToast as toast } from "@/lib/gooeyToast";
import { useIsMobile } from "@/Hooks/use-mobile";
import { useLaravelReactI18n } from "laravel-react-i18n";

function UploadDialog({
  onClose,
  single = false,
  imageOnly = false,
  onBuffer = null,
  options: { route: routeProp, ...optionsProp } = {},
}) {
  const isMobile = useIsMobile();
  const { t } = useLaravelReactI18n();
  const route = window.route;
  const [menu, setMenu] = useState("home");
  const [files, setFiles] = useState([]);
  const [hover, setHover] = useState(false);
  const [progress, setProgress] = useState(false);
  // true selama request upload in-flight (termasuk delay backend setelah 100%).
  const [uploading, setUploading] = useState(false);
  const [checklistFile, setChecklistFile] = useState(new Set());
  const libraryRef = useRef();
  const id = useId();

  // Batas dari server (min upload_max_filesize, post_max_size, aturan 10 MB); berkas yang lebih besar ditolak di sini (V-32).
  const maxBytes = usePage().props.uploadMaxBytes ?? 10 * 1024 * 1024;
  const maxSize = formatBytes(maxBytes);
  const addFiles = useCallback(
    (list) => {
      const incoming = Array.from(list);
      incoming
        .filter((file) => file.size > maxBytes)
        .forEach((file) =>
          toast.error(
            t("core.form.upload_dialog.too_large", {
              name: file.name,
              max: maxSize,
            }),
          ),
        );
      setFiles((prev) => [
        ...prev,
        ...incoming
          .filter((file) => file.size <= maxBytes)
          .map((file) => ({ id: generateRandom(8), file })),
      ]);
    },
    [maxBytes, maxSize, t],
  );
  // Berkas yang ditolak server (`files.N`) dikeluarkan dari daftar (T-SETTINGS-27).
  const dropRejected = useCallback((sent, errors) => {
    const rejected = new Set(
      Object.keys(errors ?? {})
        .map((key) => key.match(/^files\.(\d+)$/)?.[1])
        .filter(Boolean)
        .map((index) => sent[index]?.id),
    );
    if (rejected.size) {
      setFiles((prev) => prev.filter((file) => !rejected.has(file.id)));
    }
  }, []);
  const updateFile = useCallback((id, payload) => {
    setFiles((prev) => {
      const updatedFiles = prev.map((f) => {
        if (f.id === id) {
          return { ...f, ...payload };
        }
        return f;
      });
      return updatedFiles;
    });
  });
  const removeFile = useCallback((id) => {
    setFiles((prev) => prev.filter((file) => file.id !== id));
  }, []);

  const onDrop = useCallback(
    (e) => {
      e.preventDefault();
      setHover(false);
      if (e.dataTransfer.items) {
        [...e.dataTransfer.items].forEach((item) => {
          if (item.kind != "file") return;
          const file = item.getAsFile();
          // if (!typeValidation(file.type)) return;
          addFiles([file]);
        });
      } else {
        addFiles(e.dataTransfer.files);
      }
    },
    [addFiles],
  );

  const onAttach = useCallback(
    (menu, files) => {
      // Mode create (onBuffer): upload draft langsung ke files.store, simpan
      // {id,name} di buffer. Saat form disubmit, filesId[] dikirim untuk attach.
      if (onBuffer) {
        const formData = new FormData();
        if (menu == "library") {
          [...files].forEach((id) => formData.append(`filesId[]`, id));
        } else {
          files.forEach((file, index) => {
            formData.append(`files[${index}]`, file.file);
            formData.append(`isPublic[${index}]`, file.isPublic ?? false);
            formData.append(`name[${index}]`, file.name || file.file.name);
          });
        }
        setProgress({ progress: 0 });
        setUploading(true);
        axios
          .post(route("files.store"), formData, {
            headers: { "Content-Type": "multipart/form-data" },
            onUploadProgress: (e) => {
              setProgress({
                progress: e.total ? e.loaded / e.total : 0,
                loaded: e.loaded,
                total: e.total,
              });
            },
          })
          .then((res) => {
            const uploaded = Array.isArray(res.data) ? res.data : [];
            onBuffer(uploaded);
            toast.success(t("core.form.upload_success"));
            setFiles([]);
            onClose();
            setProgress(false);
            setUploading(false);
          })
          .catch((error) => {
            const errors = error?.response?.data?.errors;
            const reason =
              error?.response?.status === 413
                ? t("core.form.upload_dialog.too_large_request")
                : Object.values(errors ?? {})[0]?.[0];
            toast.error(
              reason ?? staleTabMessage(error, t("core.form.upload_failed")),
            );
            dropRejected(files, errors);
            setProgress(false);
            setUploading(false);
          });
        return;
      }
      const formData = new FormData();
      if (menu == "library") {
        files.forEach((id) => {
          formData.append(`filesId[]`, id);
        });
      } else {
        files.forEach((file, index) => {
          formData.append(`files[${index}]`, file.file);
          formData.append(`isPublic[${index}]`, file.isPublic ?? false);
          formData.append(`name[${index}]`, file.name || file.file.name);
        });
      }
      const currentPath = window.location.pathname.replace(/\/$/, "");
      const currentQueryString = window.location.search;
      const basePath = `${currentPath}/file`;
      router.post(routeProp ?? `${basePath}${currentQueryString}`, formData, {
        reset: ["attachments"],
        forceFormData: true,
        replace: true,
        preserveState: true,
        preserveScroll: true,
        showProgress: true,
        onError: (errors) => {
          toast.error(Object.values(errors)[0] ?? t("core.form.upload_failed"));
          dropRejected(files, errors);
          setProgress(false);
        },
        // Respons non-Inertia (mis. 413) tidak memanggil onError/onSuccess.
        onFinish: () => setProgress(false),
        ...optionsProp,
        onProgress: (e) => {
          setProgress(e);
        },
        onSuccess: () => {
          setFiles([]);
          onClose();
          setProgress(false);
        },
      });
    },
    [onBuffer, onClose, optionsProp, routeProp],
  );

  const getMenu = () => {
    switch (menu) {
      case "home":
        return (
          <div
            className="relative flex items-center justify-center w-full flex-col **:pointer-events-none min-h-64 overflow-y-auto"
            onDragOver={(e) => {
              e.preventDefault();
              setHover(true);
            }}
            onDragLeave={(e) => {
              e.preventDefault();
              setHover(false);
            }}
            onDrop={(e) => {
              if (single && files.length > 0) return false;
              return onDrop(e);
            }}
          >
            {/* Files To Upload */}
            {files.length > 0 && (
              <div className="flex flex-col w-full min-h-64 gap-y-2">
                <p className="mb-1 alert warning border">
                  {t("core.form.upload_dialog.max_size", { max: maxSize })}
                </p>
                {files.map((file) => (
                  <FileItem
                    {...file}
                    key={file.id}
                    onUpdate={updateFile}
                    onRemove={removeFile}
                  />
                ))}
              </div>
            )}
            {/* Dropzone File */}
            <Transition
              show={!(files && files.length > 0) || (hover && !isMobile)}
            >
              <div
                className={cn(
                  "transition ease-in-out duration-300 data-closed:opacity-0 ",
                  "absolute top-0 left-0 data flex flex-col items-center justify-center w-full min-h-64 h-full overflow-hidden border-2 border-dashed rounded-lg border-muted-foreground/30 bg-background",
                )}
              >
                <div
                  className={cn(
                    !hover && files.length <= 0
                      ? "translate-y-0"
                      : "translate-y-14",
                    "transition ease-in-out duration-300 flex flex-col items-center justify-center pt-5 pb-6",
                  )}
                >
                  <svg
                    className={cn(
                      hover ? "size-24" : "size-12",
                      "mb-4 text-muted-foreground transition-all hidden md:block",
                    )}
                    aria-hidden="true"
                    xmlns="http://www.w3.org/2000/svg"
                    fill="none"
                    viewBox="0 0 20 16"
                  >
                    <path
                      stroke="currentColor"
                      strokeLinecap="round"
                      strokeLinejoin="round"
                      strokeWidth="2"
                      d="M13 13h3a3 3 0 0 0 0-6h-.025A5.56 5.56 0 0 0 16 6.5 5.5 5.5 0 0 0 5.207 5.021C5.137 5.017 5.071 5 5 5a4 4 0 0 0 0 8h2.167M10 15V6m0 0L8 8m2-2 2 2"
                    />
                  </svg>
                  <p className="mb-2 text-sm text-muted-foreground">
                    {!hover && files.length <= 0 ? (
                      <>
                        {!isMobile ? (
                          <>
                            <span className="font-semibold">
                              {t("core.form.upload_dialog.drag_drop")}
                            </span>{" "}
                            {t("core.form.upload_dialog.drag_hint")}
                          </>
                        ) : (
                          t("core.form.upload_dialog.mobile_hint")
                        )}
                      </>
                    ) : (
                      <span className="font-semibold">
                        {t("core.form.upload_dialog.drop_here")}
                      </span>
                    )}
                  </p>
                  <div
                    className={cn(
                      !hover && files.length <= 0 ? "opacity-100" : "opacity-0",
                      "transition ease-in-out duration-300 ",
                    )}
                  >
                    <div className="gap-x-2 flex [&_svg]:rounded-full [&_svg]:bg-muted [&_svg]:p-2 [&_svg]:size-9! *:h-auto *:p-2! *:border-0! *:flex *:flex-col *:gap-y-1 *:items-center *:cursor-pointer">
                      <Button
                        className={cn(!hover && "pointer-events-auto!")}
                        variant="outline"
                        asChild
                      >
                        <label htmlFor={id}>
                          <Laptop2 /> {t("core.form.upload_dialog.my_device")}
                        </label>
                      </Button>
                      <Button
                        className={cn(!hover && "pointer-events-auto!")}
                        variant="outline"
                        onClick={() => setMenu("library")}
                      >
                        <LibraryIcon /> {t("core.form.upload_dialog.library")}
                      </Button>
                    </div>
                    <p className="mt-2 text-sm font-bold text-center text-muted-foreground">
                      {t("core.form.upload_dialog.max_size", { max: maxSize })}
                    </p>
                  </div>
                </div>
                <input
                  id={id}
                  type="file"
                  accept={imageOnly ? "image/*" : "*"}
                  className="hidden"
                  multiple
                  onChange={(e) => {
                    addFiles(e.currentTarget.files);
                    e.currentTarget.value = null;
                  }}
                />
              </div>
            </Transition>
          </div>
        );
      case "library": {
        return (
          <Library
            ref={libraryRef}
            setMenu={setMenu}
            single={single}
            imageOnly={imageOnly}
            checklistFile={checklistFile}
            setChecklistFile={setChecklistFile}
          />
        );
      }
    }
  };
  // Setelah upload 100%, backend masih menyimpan/mencatat ke tabel files
  // (ada delay). Tampilkan indikator "saving" & kunci interaksi.
  const isSaving = uploading && (progress?.progress ?? 0) >= 1;
  return (
    <DialogContent
      className="max-w-xl overflow-hidden!"
      // Antrean yang batal diunggah tidak boleh muncul lagi saat dialog dibuka ulang (GAPC-H9).
      onCloseAutoFocus={() => setFiles([])}
    >
      <DialogHeader className="pb-2 border-b">
        <DialogTitle>{t("core.form.upload_dialog.title")}</DialogTitle>
        <DialogDescription className="sr-only"></DialogDescription>
      </DialogHeader>
      {/* Saat upload berlangsung, kunci konten agar tak ada klik tak sengaja. */}
      <div
        className={cn(
          "transition-opacity",
          uploading && "pointer-events-none opacity-60 select-none",
        )}
      >
        {getMenu()}
      </div>
      {progress && (
        <div className="flex items-center w-full text-xs text-muted-foreground">
          <Progress value={progress.progress * 100} className="h-2!" />
          <p className="mx-3 text-nowrap">
            ({formatBytes(progress.loaded)} / {formatBytes(progress.total)})
          </p>
          {isSaving ? (
            <span className="flex items-center text-nowrap gap-x-1.5">
              <LoadingIcon className="size-3.5" />
              {t("core.form.saving")}
            </span>
          ) : (
            <p>{(progress.progress * 100).toFixed(1)}%</p>
          )}
        </div>
      )}
      <DialogFooter
        className={cn(
          files.length > 0 && menu === "home" && !single
            ? "justify-between!"
            : "justify-end!",
          "flex flex-row!  pt-2 border-t gap-x-2",
        )}
      >
        {files.length > 0 && menu === "home" && (
          <>
            {!single && (
              <Button
                variant="secondary"
                size="sm"
                asChild
                disabled={uploading}
                className={cn(
                  "cursor-pointer",
                  uploading && "pointer-events-none opacity-50",
                )}
              >
                <label htmlFor={id}>
                  {t("core.form.upload_dialog.browse")}
                </label>
              </Button>
            )}

            <input
              id={id}
              type="file"
              className="hidden"
              multiple
              onChange={(e) => {
                addFiles(e.currentTarget.files);
                e.currentTarget.value = null;
              }}
            />
          </>
        )}
        <Button
          disabled={
            uploading ||
            (menu == "home" ? files.length <= 0 : checklistFile.size <= 0)
          }
          size="sm"
          onClick={() =>
            onAttach(menu, menu == "library" ? checklistFile : files)
          }
        >
          {uploading && <LoadingIcon className="size-4" />}
          {isSaving
            ? t("core.form.saving")
            : uploading
              ? t("core.form.uploading")
              : t("core.form.upload_dialog.attach")}
        </Button>
      </DialogFooter>
    </DialogContent>
  );
}

export default UploadDialog;
