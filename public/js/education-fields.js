document.querySelectorAll("[data-education-fields]").forEach((fields) => {
    const levels = JSON.parse(fields.dataset.educationOptions);
    const level = fields.querySelector('[name="education_level"]');
    const school = fields.querySelector('[name="school_name"]');
    const program = fields.querySelector('[name="course_program"]');
    const year = fields.querySelector('[name="year_level"]');
    const programLabel = fields.querySelector("[data-education-program]");
    const yearLabel = fields.querySelector("[data-education-year]");
    const alwaysRequired = fields.dataset.educationRequired === "true";
    const initialYear = year.value;

    function updateRequired() {
        const required = alwaysRequired || Boolean(level.value || school.value.trim() || program.value.trim());
        [level, school, program, year].forEach(input => { input.required = required; });
    }

    function updateLevel(previousYear = year.value) {
        const config = levels[level.value];
        programLabel.textContent = config?.program ?? "Course / Program";
        yearLabel.textContent = config?.year ?? "Year Level";
        year.replaceChildren(new Option("Select " + yearLabel.textContent.toLowerCase(), ""));
        for (const choice of config?.options ?? []) {
            year.add(new Option(choice, choice, false, choice === previousYear));
        }
        year.disabled = !config;
        updateRequired();
    }

    level.addEventListener("change", () => updateLevel());
    fields.addEventListener("input", updateRequired);
    fields.closest("form")?.addEventListener("reset", () => setTimeout(() => updateLevel(initialYear), 0));
    updateLevel();
});
