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
});
