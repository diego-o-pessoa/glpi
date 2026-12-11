using System;
using System.IO;
using System.Text;

namespace AtivaAtendimento
{
    /// <summary>
    /// Rascunho da resposta por chamado em %LOCALAPPDATA%\AtivaAtendimento\rascunhos\<id>.txt:
    /// o que foi escrito e nao enviado volta ao abrir o chamado de novo (ou o programa).
    /// </summary>
    internal static class Drafts
    {
        private static string Dir => Path.Combine(Settings.DataDir, "rascunhos");

        private static string FileOf(int id) => Path.Combine(Dir, id + ".txt");

        public static string Load(int id)
        {
            try
            {
                var f = FileOf(id);
                return id > 0 && File.Exists(f) ? File.ReadAllText(f, Encoding.UTF8) : "";
            }
            catch (Exception ex)
            {
                Log.Write("rascunho: " + ex.Message);
                return "";
            }
        }

        /// <summary>Grava o texto; vazio apaga o rascunho.</summary>
        public static void Save(int id, string text)
        {
            if (id <= 0) return;
            try
            {
                var f = FileOf(id);
                if (string.IsNullOrWhiteSpace(text))
                {
                    if (File.Exists(f)) File.Delete(f);
                    return;
                }
                Directory.CreateDirectory(Dir);
                File.WriteAllText(f, text, Encoding.UTF8);
            }
            catch (Exception ex)
            {
                Log.Write("rascunho: " + ex.Message);
            }
        }
    }
}
