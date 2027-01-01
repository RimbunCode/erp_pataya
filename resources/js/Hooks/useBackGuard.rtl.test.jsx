import { afterEach, describe, expect, it, vi } from "vitest";
import { renderHook } from "@testing-library/react";

import useBackGuard from "./useBackGuard";
import { useIsDirtyForm } from "./useIsDirtyForm";

describe("useBackGuard", () => {
  afterEach(() => {
    delete window.navigation;
    vi.restoreAllMocks();
  });

  const setup = () => {
    const navigation = Object.assign(new EventTarget(), {
      currentEntry: { index: 2 },
    });
    window.navigation = navigation;
    const go = vi.spyOn(window.history, "go").mockImplementation(() => {});
    const inertia = vi.fn();
    window.addEventListener("popstate", inertia);
    const hook = renderHook(() =>
      useBackGuard({ active: true, saveDraft: () => {} }),
    );
    return { navigation, go, inertia, hook };
  };

  it("GAPB-16: Back ditahan, dikembalikan, lalu diteruskan saat memilih tinggalkan", () => {
    const { navigation, go, inertia, hook } = setup();

    navigation.currentEntry = { index: 1 };
    window.dispatchEvent(new PopStateEvent("popstate"));

    expect(inertia).not.toHaveBeenCalled();
    expect(go).toHaveBeenLastCalledWith(1);
    expect(useIsDirtyForm.getState().showAlert).toBe(true);

    navigation.currentEntry = { index: 2 };
    window.dispatchEvent(new PopStateEvent("popstate"));
    expect(inertia).not.toHaveBeenCalled();

    useIsDirtyForm.getState().leave();
    expect(go).toHaveBeenLastCalledWith(-1);
    window.dispatchEvent(new PopStateEvent("popstate"));
    expect(inertia).toHaveBeenCalledTimes(1);

    hook.unmount();
    window.removeEventListener("popstate", inertia);
  });

  const back = (navigation) => {
    navigation.currentEntry = { index: 1 };
    window.dispatchEvent(new PopStateEvent("popstate"));
    navigation.currentEntry = { index: 2 };
    window.dispatchEvent(new PopStateEvent("popstate"));
  };

  it("Batal menutup dialog tanpa berpindah", () => {
    const { navigation, go, inertia, hook } = setup();
    back(navigation);

    useIsDirtyForm.getState().cancel();

    expect(useIsDirtyForm.getState().showAlert).toBe(false);
    expect(go).toHaveBeenCalledTimes(1);
    hook.unmount();
    window.removeEventListener("popstate", inertia);
  });

  it("Simpan sebagai draf memanggil saveDraft semua form kotor, dengan satu konfirmasi", () => {
    const { navigation, go, inertia, hook } = setup();
    const saveDraft = vi.fn();
    const second = renderHook(() =>
      useBackGuard({ active: true, draftKey: "dialog", saveDraft }),
    );
    back(navigation);

    useIsDirtyForm.getState().saveAsDraft();

    expect(saveDraft).toHaveBeenCalledTimes(1);
    expect(useIsDirtyForm.getState().keepDraftOnClean.dialog).toBe(true);
    expect(go).toHaveBeenLastCalledWith(-1);
    window.dispatchEvent(new PopStateEvent("popstate"));
    expect(inertia).toHaveBeenCalledTimes(1);
    expect(useIsDirtyForm.getState().showAlert).toBe(false);
    second.unmount();
    hook.unmount();
    window.removeEventListener("popstate", inertia);
  });

  it("tanpa draf, pilihan simpan sebagai draf kosong", () => {
    const navigation = Object.assign(new EventTarget(), {
      currentEntry: { index: 2 },
    });
    window.navigation = navigation;
    vi.spyOn(window.history, "go").mockImplementation(() => {});
    const hook = renderHook(() => useBackGuard({ active: true }));

    back(navigation);

    expect(useIsDirtyForm.getState().saveAsDraft).toBeNull();
    hook.unmount();
  });

  it("tanpa Navigation API tidak ada penjaga", () => {
    const inertia = vi.fn();
    window.addEventListener("popstate", inertia);
    const hook = renderHook(() => useBackGuard({ active: true }));

    window.dispatchEvent(new PopStateEvent("popstate"));

    expect(inertia).toHaveBeenCalledTimes(1);
    hook.unmount();
    window.removeEventListener("popstate", inertia);
  });
});
