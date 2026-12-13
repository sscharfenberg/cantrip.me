import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import ProgressSteps, { type ProgressStep } from "../ProgressSteps.vue";

const render = (steps: ProgressStep[]) => mount(ProgressSteps, { props: { steps } });

const step = (state: ProgressStep["state"], extra: Partial<ProgressStep> = {}): ProgressStep => ({
    key: state,
    label: `Step ${state}`,
    state,
    ...extra
});

describe("ProgressSteps", () => {
    it("marks each step by its state", () => {
        const wrapper = render([step("done"), step("failed"), step("active"), step("pending")]);
        const items = wrapper.findAll(".progress-steps__step");

        expect(items.map(item => item.classes().find(c => c.startsWith("progress-steps__step--")))).toEqual([
            "progress-steps__step--done",
            "progress-steps__step--failed",
            "progress-steps__step--active",
            "progress-steps__step--pending"
        ]);
        expect(items[0].find("svg").classes()).toContain("check");
        expect(items[1].find("svg").classes()).toContain("error");
        expect(items[2].find(".loading-spinner").exists()).toBe(true);
        expect(items[3].find(".progress-steps__dot").exists()).toBe(true);
        expect(items[2].attributes("aria-current")).toBe("step");
        expect(items[3].attributes("aria-current")).toBeUndefined();
    });

    it("shows a bar instead of the spinner when the progress is known", () => {
        const wrapper = render([step("active", { progress: 42 })]);
        const bar = wrapper.find("[role=progressbar]");

        expect(wrapper.find(".loading-spinner").exists()).toBe(false);
        expect(bar.attributes("aria-valuenow")).toBe("42");
        expect(bar.attributes("style")).toContain("--progress: 42%");
        expect(bar.find(".progress-steps__fill").exists()).toBe(true);
        expect(bar.find(".progress-steps__cover").exists()).toBe(true);
        expect(bar.find(".progress-steps__value").text()).toBe("42%");
    });

    it("keeps a finished step's bar, and shows none before a step starts", () => {
        const wrapper = render([step("done", { progress: 100 }), step("pending", { progress: 0 })]);
        const [done, pending] = wrapper.findAll(".progress-steps__step");

        expect(done.find("[role=progressbar]").attributes("aria-valuenow")).toBe("100");
        expect(pending.find("[role=progressbar]").exists()).toBe(false);
    });

    it("says each step's state to screen readers and shows its detail", () => {
        const wrapper = render([step("failed", { detail: "The file is too large." })]);

        expect(wrapper.find(".sr-only").text()).toBe("(components.progress_steps.states.failed)");
        expect(wrapper.find(".progress-steps__detail").text()).toBe("The file is too large.");
        expect(wrapper.find("ol").attributes("aria-live")).toBe("polite");
    });
});
