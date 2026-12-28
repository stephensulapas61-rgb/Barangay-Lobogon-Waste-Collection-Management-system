<style>
    .page-refresh-button {
        position: fixed;
        right: 1rem;
        bottom: 1rem;
        z-index: 1050;
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        padding: 0.6rem 0.9rem;
        border: 1px solid #0b6e28;
        border-radius: 0.5rem;
        background: #0b6e28;
        color: #fff;
        font: inherit;
        font-weight: 600;
        cursor: pointer;
        box-shadow: 0 2px 8px rgb(0 0 0 / 18%);
    }

    .page-refresh-button:hover {
        background: #095920;
    }

    .page-refresh-button:focus-visible {
        outline: 3px solid #86efac;
        outline-offset: 3px;
    }
</style>
<button class="page-refresh-button" type="button" onclick="window.location.reload()" aria-label="Refresh this page">
    <svg aria-hidden="true" width="16" height="16" viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg">
        <path d="M13.5 5.5V2.5M13.5 5.5H10.5M13.5 5.5A6 6 0 1 0 14 8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>
    Refresh
</button>
