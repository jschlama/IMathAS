-- Print to Word for the imathas-nx app (fork-only file), used by course/nxprintword.php:
-- a paragraph that is just PAGEBREAK becomes a page break in Word, as printlayoutword.php's
-- version separator does on the pandoc service.
function Para(el)
  if #el.content == 1 and el.content[1].t == 'Str' and el.content[1].text == 'PAGEBREAK' then
    return pandoc.RawBlock('openxml', '<w:p><w:r><w:br w:type="page"/></w:r></w:p>')
  end
end
