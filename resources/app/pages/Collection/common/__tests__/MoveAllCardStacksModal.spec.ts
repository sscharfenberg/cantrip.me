import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import type { Container } from "Types/container.ts";
import MoveAllCardStacksModal from "../MoveAllCardStacksModal.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const binder = { id: "c1", name: "Binder", totalCards: 12, totalPrice: 0 } as unknown as Container;

describe("MoveAllCardStacksModal", () => {
    it("names the container the cards leave in its title", () => {
        setTestMessages({
            de: { pages: { container_page: { mass_move: { title: "Alle Karten von {source} verschieben?" } } } }
        });
        mount(MoveAllCardStacksModal, { props: { container: binder, containers: [] }, attachTo: document.body });

        // The modal teleports into <body>.
        expect(document.querySelector("cite")?.textContent).toBe("Binder");
        expect(document.body.textContent).toContain("Alle Karten von Binder verschieben?");
    });
});
