<?xml version="1.0" encoding="UTF-8"?>
<!-- Gibt das Prüfergebnis des KoSIT-Prüfers unverändert aus. TESTS/einvoice/abnahme.php liest daraus die verletzten Regeln. -->
<xsl:stylesheet xmlns:xsl="http://www.w3.org/1999/XSL/Transform" xmlns:xs="http://www.w3.org/2001/XMLSchema"
                xmlns:in="http://www.xoev.de/de/validator/framework/1/createreportinput" exclude-result-prefixes="xs in" version="2.0">
    <xsl:output method="xml" indent="no"/>
    <xsl:param name="input-document" as="document-node(element())" required="yes"/>
    <xsl:template match="in:createReportInput">
        <bericht><xsl:copy-of select="node()"/></bericht>
    </xsl:template>
</xsl:stylesheet>
