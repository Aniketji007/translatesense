const capitalizeText = (text = "") => {
    if (typeof text !== "string" || !text.trim()) return null;

    return text.charAt(0).toUpperCase() + text.slice(1);
};

export default capitalizeText;