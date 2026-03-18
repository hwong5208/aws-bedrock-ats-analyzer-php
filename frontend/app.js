// API URL — will be updated after CDK deployment
const API_URL = "https://hkgblpuv4b.execute-api.us-west-2.amazonaws.com/analyze";

document.addEventListener('DOMContentLoaded', () => {
    // DOM Elements
    const form = document.getElementById('analyzerForm');
    const jobDescriptionInput = document.getElementById('jobDescription');
    const resumeFileInput = document.getElementById('resumeFile');
    const fileNameDisplay = document.getElementById('fileNameDisplay');
    const dropZone = document.getElementById('dropZone');
    const uploadIcon = document.getElementById('uploadIcon');

    const submitBtn = document.getElementById('submitBtn');
    const btnText = document.getElementById('btnText');
    const btnLoader = document.getElementById('btnLoader');

    const errorState = document.getElementById('errorState');
    const errorText = document.getElementById('errorText');
    const resultsSection = document.getElementById('resultsSection');

    // Results DOM
    const scoreValue = document.getElementById('scoreValue');
    const scoreProgress = document.getElementById('scoreProgress');
    const scoreLabel = document.getElementById('scoreLabel');
    const scoreBgGlow = document.getElementById('scoreBgGlow');
    const matchingKeywordsBox = document.getElementById('matchingKeywords');
    const missingKeywordsBox = document.getElementById('missingKeywords');
    const feedbackText = document.getElementById('feedbackText');

    // --- File Selection and Drag'n'Drop UI --- //

    function updateFileDisplay(fileName) {
        if (fileName) {
            fileNameDisplay.textContent = `Selected: ${fileName}`;
            fileNameDisplay.style.color = 'var(--accent)';
            dropZone.classList.add('file-selected');
            uploadIcon.style.color = 'var(--accent)';
        } else {
            fileNameDisplay.textContent = 'Maximum file size: 10MB';
            fileNameDisplay.style.color = 'var(--text-faint)';
            dropZone.classList.remove('file-selected');
            uploadIcon.style.color = 'var(--text-faint)';
        }
    }

    resumeFileInput.addEventListener('change', (e) => {
        if (e.target.files.length > 0) {
            updateFileDisplay(e.target.files[0].name);
        } else {
            updateFileDisplay(null);
        }
    });

    dropZone.addEventListener('dragover', (e) => {
        e.preventDefault();
        dropZone.classList.add('drag-over');
    });

    dropZone.addEventListener('dragleave', (e) => {
        e.preventDefault();
        dropZone.classList.remove('drag-over');
    });

    dropZone.addEventListener('drop', (e) => {
        e.preventDefault();
        dropZone.classList.remove('drag-over');

        if (e.dataTransfer.files.length) {
            const file = e.dataTransfer.files[0];
            if (file.type === "application/pdf" || file.name.toLowerCase().endsWith(".pdf")) {
                resumeFileInput.files = e.dataTransfer.files;
                updateFileDisplay(file.name);
            } else {
                showError("Please drop a valid .pdf file.");
            }
        }
    });

    // --- PDF parsing via Client-Side pdf.js --- //

    async function extractPdfText(file) {
        try {
            const arrayBuffer = await file.arrayBuffer();
            const pdf = await pdfjsLib.getDocument({ data: arrayBuffer }).promise;

            let fullText = "";
            for (let i = 1; i <= pdf.numPages; i++) {
                const page = await pdf.getPage(i);
                const textContent = await page.getTextContent();
                const pageText = textContent.items.map(item => item.str).join(" ");
                fullText += pageText + " \n";
            }

            return fullText;
        } catch (err) {
            console.error("PDF Parse error:", err);
            throw new Error("Failed to read PDF file. Make sure it's a valid, unencrypted text-based PDF.");
        }
    }

    // --- Form Submission & API Call --- //

    form.addEventListener('submit', async (e) => {
        e.preventDefault();

        // Hide errors and results
        errorState.style.display = 'none';
        resultsSection.style.opacity = '0';
        setTimeout(() => { resultsSection.style.display = 'none'; }, 300);

        const jobDesc = jobDescriptionInput.value.trim();
        const pdfFile = resumeFileInput.files[0];

        if (!jobDesc) {
            showError("Please paste the job description.");
            return;
        }

        if (!pdfFile || !pdfFile.type.includes("pdf")) {
            showError("Please upload a valid PDF resume document.");
            return;
        }

        setLoading(true);

        try {
            // 1. Local Browser Processing
            const resumeText = await extractPdfText(pdfFile);

            if (resumeText.replace(/\s/g, '').length < 50) {
                throw new Error("Could not extract enough text from the PDF. It may be an image-only scan.");
            }

            // 2. Network Request to AWS API Gateway (PHP Lambda)
            const response = await fetch(API_URL, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json"
                },
                body: JSON.stringify({
                    job_description: jobDesc,
                    resume_text: resumeText
                })
            });

            if (!response.ok) {
                const errText = await response.text();
                throw new Error(`Server API Error (${response.status}): ${errText}`);
            }

            const data = await response.json();

            // 3. Update DOM with Results
            renderResults(data);

        } catch (err) {
            showError(err.message);
        } finally {
            setLoading(false);
        }
    });

    function setLoading(isLoading) {
        if (isLoading) {
            submitBtn.disabled = true;
            submitBtn.style.opacity = '0.7';
            submitBtn.classList.add('animate-pulse');
            btnText.innerHTML = 'Analyzing Matrix...';
            btnLoader.style.display = 'block';
        } else {
            submitBtn.disabled = false;
            submitBtn.style.opacity = '1';
            submitBtn.classList.remove('animate-pulse');
            btnText.innerHTML = `Analyze Match <svg style="margin-left: 8px; width: 20px; height: 20px; transition: transform var(--transition);" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"></path></svg>`;
            btnLoader.style.display = 'none';
        }
    }

    function showError(message) {
        errorText.textContent = message;
        errorState.style.display = 'flex';
    }

    // --- Render Output Graphics --- //

    function renderResults(data) {
        // Clear previous
        matchingKeywordsBox.innerHTML = '';
        missingKeywordsBox.innerHTML = '';
        scoreValue.textContent = '0';

        const score = Math.max(0, Math.min(100, data.ats_score || 0));

        // Circle SVG (r=62) -> circumference approx 389.5
        const circumference = 389.5;
        const offset = circumference - (score / 100) * circumference;

        // Reset score ring classes
        scoreProgress.classList.remove('score-excellent', 'score-average', 'score-needs-work');
        scoreLabel.className = 'score-badge';

        if (score >= 75) {
            scoreProgress.classList.add('score-excellent');
            scoreBgGlow.style.background = 'linear-gradient(135deg, rgba(52,211,153,0.08), rgba(6,182,212,0.06))';
            scoreLabel.textContent = "Excellent";
            scoreLabel.classList.add('score-badge-excellent');
        } else if (score >= 50) {
            scoreProgress.classList.add('score-average');
            scoreBgGlow.style.background = 'linear-gradient(135deg, rgba(251,191,36,0.08), rgba(245,158,11,0.06))';
            scoreLabel.textContent = "Average";
            scoreLabel.classList.add('score-badge-average');
        } else {
            scoreProgress.classList.add('score-needs-work');
            scoreBgGlow.style.background = 'linear-gradient(135deg, rgba(248,113,113,0.08), rgba(239,68,68,0.06))';
            scoreLabel.textContent = "Needs Work";
            scoreLabel.classList.add('score-badge-needs-work');
        }

        // Keywords injection
        const matching = data.matching_keywords || [];
        const missing = data.missing_keywords || [];

        if (matching.length === 0) {
            matchingKeywordsBox.innerHTML = '<span style="color: var(--text-faint); font-size: 0.875rem; font-style: italic; width: 100%; text-align: center; padding: 8px 0;">No key matches found.</span>';
        } else {
            matching.forEach(kw => {
                const el = document.createElement('span');
                el.className = "pill";
                el.style.cssText = "padding: 6px 12px; background: rgba(52,211,153,0.08); color: var(--green); border: 1px solid rgba(52,211,153,0.2); border-radius: 6px; font-size: 0.82rem; font-weight: 500; display: inline-flex; align-items: center;";
                el.innerHTML = `<svg style="width: 12px; height: 12px; margin-right: 6px; opacity: 0.7;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>${kw}`;
                matchingKeywordsBox.appendChild(el);
            });
        }

        if (missing.length === 0) {
            missingKeywordsBox.innerHTML = '<span style="color: var(--text-faint); font-size: 0.875rem; font-style: italic; width: 100%; text-align: center; padding: 8px 0;">Looks solid! No major missing keywords.</span>';
        } else {
            missing.forEach(kw => {
                const el = document.createElement('span');
                el.className = "pill";
                el.style.cssText = "padding: 6px 12px; background: rgba(248,113,113,0.08); color: var(--red); border: 1px solid rgba(248,113,113,0.2); border-radius: 6px; font-size: 0.82rem; font-weight: 500; display: inline-flex; align-items: center;";
                el.innerHTML = `<svg style="width: 12px; height: 12px; margin-right: 6px; opacity: 0.7;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>${kw}`;
                missingKeywordsBox.appendChild(el);
            });
        }

        // Feedback text
        feedbackText.textContent = data.actionable_feedback || "No actionable feedback was returned from the AI.";

        // Reveal section
        resultsSection.style.display = 'block';
        void resultsSection.offsetWidth; // Force reflow
        resultsSection.style.opacity = '1';

        // Smooth scroll to results
        setTimeout(() => {
            resultsSection.scrollIntoView({ behavior: 'smooth', block: 'end' });
        }, 100);

        // Score animation
        setTimeout(() => {
            scoreProgress.style.strokeDashoffset = offset;

            // Numeric counter
            let current = 0;
            const duration = 1500;
            const fps = 60;
            const ticks = duration / (1000 / fps);
            const inc = score / ticks;

            const timer = setInterval(() => {
                current += inc;
                if (current >= score) {
                    current = score;
                    clearInterval(timer);
                }
                scoreValue.textContent = Math.round(current);
            }, 1000 / fps);
        }, 400);
    }
});
